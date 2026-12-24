<?php

declare(strict_types=1);

namespace VzgCoders\AiRouter\Mesh;

use InvalidArgumentException;
use JsonException;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\SocketServer;
use RuntimeException;
use Throwable;
use VzgCoders\AiRouter\Model\ModelResult;
use VzgCoders\AiRouter\Router;

use function React\Promise\Timer\timeout;

/**
 * Opt-in loopback-only (127.0.0.1) RM01 worker exposing AI-Router translation as `ai.translate`.
 *
 * Wire framing matches Rigmesh RM01:
 *   4 bytes ASCII magic "RM01"
 *   4 bytes big-endian uint32 header JSON length
 *   4 bytes big-endian uint32 payload length
 *   N bytes UTF-8 JSON header
 *   M bytes raw payload
 *
 * Never binds outside 127.0.0.1, validates auth tokens in constant time, and never logs prompt text or tokens.
 */
final class MeshTranslationWorker
{
    public const MAGIC = 'RM01';
    public const PREFIX_BYTES = 12;
    public const IPC_SCHEMA = 'rigmesh.ipc.v1';
    public const RESULT_SCHEMA = 'ai.translate.v1';
    public const WORKLOAD_ID = 'ai.translate';
    public const CAPABILITY_SCOPE = 'compute';
    public const FEATURES = ['ai_router', 'ollama'];
    public const INFO_FILE = 'ipc.json';
    public const TOKEN_FILE = 'ipc-token';
    public const LOOPBACK_HOST = '127.0.0.1';

    public const DEFAULT_MAX_HEADER_BYTES = 131_072; // 128 KiB (within Rigmesh 256 KiB limit)
    public const DEFAULT_MAX_PAYLOAD_BYTES = 65_536; // 64 KiB
    public const DEFAULT_MAX_TEXT_LENGTH = 4096;
    public const MAX_TRANSLATED_TEXT_LENGTH = 16_384;
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;
    public const MIN_TIMEOUT_SECONDS = 0.1;
    public const MAX_TIMEOUT_SECONDS = 120.0;

    public const PROVENANCE_MEASURED = 'measured';
    public const PROVENANCE_SIMULATED = 'simulated';

    private const LANG_PATTERN = '/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})?$/D';
    private const TOKEN_HEX_PATTERN = '/^[0-9a-f]{64}$/iD';

    /** @var callable(string, string, string): PromiseInterface<array{translated_text: string, provider: string, provenance?: string}> */
    private $translator;
    private readonly LoopInterface $loop;
    private ?SocketServer $server = null;
    private ?string $boundAddress = null;
    private ?int $boundPort = null;

    /**
     * @param callable(string, string, string): PromiseInterface<array{translated_text: string, provider: string, provenance?: string}> $translator
     */
    public function __construct(
        private readonly string $authToken,
        callable $translator,
        private readonly string $defaultProvenance = self::PROVENANCE_MEASURED,
        private readonly int $maxTextLength = self::DEFAULT_MAX_TEXT_LENGTH,
        private readonly float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        private readonly int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
        ?LoopInterface $loop = null,
    ) {
        if ($authToken === '') {
            throw new InvalidArgumentException('Mesh worker auth token must not be empty.');
        }
        self::assertValidProvenance($defaultProvenance);
        if ($maxTextLength < 1 || $maxTextLength > self::DEFAULT_MAX_TEXT_LENGTH) {
            throw new InvalidArgumentException('maxTextLength must be between 1 and ' . self::DEFAULT_MAX_TEXT_LENGTH . '.');
        }
        if (!is_finite($timeoutSeconds) || $timeoutSeconds < self::MIN_TIMEOUT_SECONDS || $timeoutSeconds > self::MAX_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException('timeoutSeconds must be between ' . self::MIN_TIMEOUT_SECONDS . ' and ' . self::MAX_TIMEOUT_SECONDS . '.');
        }
        if ($maxHeaderBytes <= 0 || $maxPayloadBytes < 0) {
            throw new InvalidArgumentException('Invalid RM01 frame size limits.');
        }

        $this->translator = $translator;
        $this->loop = $loop ?? Loop::get();
    }

    /**
     * Create a worker backed by AI-Router's local-first Router (Ollama -> Claude -> OpenAI -> Copilot).
     */
    public static function fromRouter(
        Router $router,
        string $authToken,
        string $provenance = self::PROVENANCE_MEASURED,
        int $maxTextLength = self::DEFAULT_MAX_TEXT_LENGTH,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?LoopInterface $loop = null,
    ): self {
        self::assertValidProvenance($provenance);

        $translator = static function (string $text, string $sourceLang, string $targetLang) use ($router, $provenance): PromiseInterface {
            $prompt = self::buildTranslationPrompt($text, $sourceLang, $targetLang);

            return $router->run($prompt)->then(
                static function (array $outcome) use ($provenance): array {
                    $result = $outcome['result'] ?? null;
                    if (!$result instanceof ModelResult || !$result->transportSuccess) {
                        throw new RuntimeException('translation provider failed');
                    }
                    $translated = trim($result->content);
                    if ($translated === '') {
                        throw new RuntimeException('translation provider returned empty output');
                    }

                    return [
                        'translated_text' => $translated,
                        'provider' => $result->model,
                        'provenance' => $provenance,
                    ];
                },
                static function (): never {
                    throw new RuntimeException('translation provider failed');
                },
            );
        };

        return new self(
            authToken: $authToken,
            translator: $translator,
            defaultProvenance: $provenance,
            maxTextLength: $maxTextLength,
            timeoutSeconds: $timeoutSeconds,
            loop: $loop,
        );
    }

    /**
     * @param array<string, mixed> $header
     */
    public static function encodeFrame(
        array $header,
        string $payload = '',
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): string {
        try {
            $headerJson = json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Frame header is not JSON-encodable.', 0, $e);
        }

        $headerLen = strlen($headerJson);
        $payloadLen = strlen($payload);
        if ($headerLen <= 0 || $headerLen > $maxHeaderBytes) {
            throw new InvalidArgumentException("Header exceeds max size ({$headerLen} > {$maxHeaderBytes}).");
        }
        if ($payloadLen > $maxPayloadBytes) {
            throw new InvalidArgumentException("Payload exceeds max size ({$payloadLen} > {$maxPayloadBytes}).");
        }

        return self::MAGIC . pack('NN', $headerLen, $payloadLen) . $headerJson . $payload;
    }

    /**
     * Drain all complete RM01 frames from a streaming byte buffer, leaving any trailing partial frame.
     *
     * @return list<array{header: array<string, mixed>, payload: string}>
     */
    public static function drainFrames(
        string &$buffer,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): array {
        $frames = [];
        $offset = 0;
        $total = strlen($buffer);

        while ($total - $offset >= self::PREFIX_BYTES) {
            if (substr($buffer, $offset, 4) !== self::MAGIC) {
                throw new RuntimeException('Invalid frame magic.');
            }

            /** @var array{1: int, 2: int}|false $lengths */
            $lengths = unpack('N2', substr($buffer, $offset + 4, 8));
            if ($lengths === false) {
                throw new RuntimeException('Invalid frame length prefix.');
            }
            $headerLen = $lengths[1];
            $payloadLen = $lengths[2];

            if ($headerLen <= 0 || $headerLen > $maxHeaderBytes) {
                throw new RuntimeException("Frame header length out of bounds: {$headerLen}.");
            }
            if ($payloadLen < 0 || $payloadLen > $maxPayloadBytes) {
                throw new RuntimeException("Frame payload length out of bounds: {$payloadLen}.");
            }

            $frameSize = self::PREFIX_BYTES + $headerLen + $payloadLen;
            if ($total - $offset < $frameSize) {
                break;
            }

            $headerRaw = substr($buffer, $offset + self::PREFIX_BYTES, $headerLen);
            $payload = substr($buffer, $offset + self::PREFIX_BYTES + $headerLen, $payloadLen);

            try {
                $decoded = json_decode($headerRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuntimeException('Malformed JSON frame header.', 0, $e);
            }

            if (!is_array($decoded)) {
                throw new RuntimeException('Frame header must decode to an object/array.');
            }

            $frames[] = ['header' => $decoded, 'payload' => $payload];
            $offset += $frameSize;
        }

        if ($offset > 0) {
            $buffer = substr($buffer, $offset);
        }

        return $frames;
    }

    /**
     * @return array{header: array<string, mixed>, payload: string}
     */
    public static function decodeSingleFrame(
        string $bytes,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): array {
        $buffer = $bytes;
        $frames = self::drainFrames($buffer, $maxHeaderBytes, $maxPayloadBytes);
        if (count($frames) !== 1 || $buffer !== '') {
            throw new RuntimeException('Expected exactly one complete RM01 frame.');
        }

        return $frames[0];
    }

    /**
     * Strictly accept only 127.0.0.1:PORT (or tcp://127.0.0.1:PORT).
     *
     * @return array{host: string, port: int}
     */
    public static function parseLoopbackListen(string $listen): array
    {
        $trimmed = trim($listen);
        $addr = str_starts_with(strtolower($trimmed), 'tcp://') ? substr($trimmed, 6) : $trimmed;
        $colon = strrpos($addr, ':');
        if ($colon === false) {
            throw new InvalidArgumentException('Listen address must be 127.0.0.1:PORT.');
        }

        $host = substr($addr, 0, $colon);
        $portRaw = substr($addr, $colon + 1);
        if ($host !== self::LOOPBACK_HOST) {
            throw new InvalidArgumentException('Mesh worker only allows loopback bind address 127.0.0.1.');
        }
        if (preg_match('/^\d{1,5}$/D', $portRaw) !== 1 || (int) $portRaw > 65535) {
            throw new InvalidArgumentException('Listen port must be between 0 and 65535.');
        }

        return ['host' => self::LOOPBACK_HOST, 'port' => (int) $portRaw];
    }

    /**
     * Validate a BCP-47-like language code matching `^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})?$`.
     */
    public static function isValidLanguageCode(mixed $value): bool
    {
        return is_string($value) && preg_match(self::LANG_PATTERN, $value) === 1;
    }

    /**
     * Validate a 64-character hexadecimal Rigmesh IPC token.
     */
    public static function isValidHexToken(mixed $value): bool
    {
        return is_string($value) && preg_match(self::TOKEN_HEX_PATTERN, $value) === 1;
    }

    /**
     * Read and strictly validate Rigmesh `<stateDir>/ipc.json` and its 64-hex token file.
     *
     * @return array{schema: string, host: string, port: int, pid: int, token: string, token_file: string}
     */
    public static function readIpcEndpoint(string $stateDir): array
    {
        if ($stateDir === '') {
            throw new InvalidArgumentException('IPC state directory must not be empty.');
        }

        $baseDir = rtrim($stateDir, '/\\');
        $infoPath = $baseDir . DIRECTORY_SEPARATOR . self::INFO_FILE;
        if (!is_file($infoPath)) {
            throw new RuntimeException('IPC discovery file ipc.json not found.');
        }

        $rawInfo = @file_get_contents($infoPath);
        if ($rawInfo === false) {
            throw new RuntimeException('Unable to read ipc.json.');
        }

        try {
            $data = json_decode($rawInfo, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid JSON in ipc.json.');
        }

        if (!is_array($data)
            || ($data['schema'] ?? null) !== self::IPC_SCHEMA
            || ($data['host'] ?? null) !== self::LOOPBACK_HOST
            || !is_int($data['port'] ?? null) || $data['port'] < 1 || $data['port'] > 65535
            || !is_int($data['pid'] ?? null) || $data['pid'] < 1
            || !is_string($data['token_file'] ?? null)
            || $data['token_file'] === ''
            || $data['token_file'] !== basename($data['token_file'])
        ) {
            throw new RuntimeException('Invalid rigmesh.ipc.v1 descriptor in ipc.json.');
        }

        $tokenPath = $baseDir . DIRECTORY_SEPARATOR . $data['token_file'];
        if (!is_file($tokenPath)) {
            throw new RuntimeException('IPC token file not found.');
        }

        $rawToken = @file_get_contents($tokenPath);
        if ($rawToken === false) {
            throw new RuntimeException('Unable to read IPC token file.');
        }

        $token = rtrim($rawToken, "\r\n");
        if (!self::isValidHexToken($token)) {
            throw new RuntimeException('IPC token must be exactly 64 hexadecimal characters.');
        }

        return [
            'schema' => $data['schema'],
            'host' => $data['host'],
            'port' => $data['port'],
            'pid' => $data['pid'],
            'token' => $token,
            'token_file' => $data['token_file'],
        ];
    }

    /**
     * Atomically publish `ipc-token` (owner-only mode on POSIX) and `ipc.json` (`rigmesh.ipc.v1`).
     *
     * @return array{schema: string, host: string, port: int, pid: int, php_version: string, started_unix: int, token_file: string}
     */
    public static function writeIpcDiscoveryFiles(string $stateDir, int $port, string $token): array
    {
        if ($stateDir === '') {
            throw new InvalidArgumentException('IPC state directory must not be empty.');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('IPC port must be between 1 and 65535.');
        }
        if (!self::isValidHexToken($token)) {
            throw new InvalidArgumentException('IPC token must be exactly 64 hexadecimal characters.');
        }

        if (!is_dir($stateDir) && !@mkdir($stateDir, 0o700, true) && !is_dir($stateDir)) {
            throw new RuntimeException('Cannot create IPC state directory.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($stateDir, 0o700);
        }

        $baseDir = rtrim($stateDir, '/\\');
        $tokenPath = $baseDir . DIRECTORY_SEPARATOR . self::TOKEN_FILE;
        $infoPath = $baseDir . DIRECTORY_SEPARATOR . self::INFO_FILE;

        self::writeAtomic($tokenPath, $token, 0o600);

        $info = [
            'schema' => self::IPC_SCHEMA,
            'host' => self::LOOPBACK_HOST,
            'port' => $port,
            'pid' => (int) getmypid(),
            'php_version' => PHP_VERSION,
            'started_unix' => time(),
            'token_file' => self::TOKEN_FILE,
        ];

        try {
            self::writeAtomic($infoPath, json_encode($info, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", 0o600);
        } catch (Throwable $e) {
            @unlink($tokenPath);
            throw $e;
        }

        return $info;
    }

    /**
     * Send a single authenticated RM01 request to a Rigmesh IPC endpoint discovered from `<stateDir>/ipc.json`.
     *
     * @param array<string, mixed> $header
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public static function sendRequestToStateDir(
        string $stateDir,
        array $header,
        string $payload = '',
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?LoopInterface $loop = null,
    ): PromiseInterface {
        $endpoint = self::readIpcEndpoint($stateDir);

        return self::sendRequest(
            $endpoint['host'],
            $endpoint['port'],
            $endpoint['token'],
            $header,
            $payload,
            $timeoutSeconds,
            $loop,
        );
    }

    /**
     * Send a single authenticated RM01 request strictly over 127.0.0.1.
     *
     * @param array<string, mixed> $header
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public static function sendRequest(
        string $host,
        int $port,
        string $token,
        array $header,
        string $payload = '',
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        ?LoopInterface $loop = null,
    ): PromiseInterface {
        if ($host !== self::LOOPBACK_HOST) {
            throw new InvalidArgumentException('RM01 client only allows loopback host 127.0.0.1.');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('RM01 client port must be between 1 and 65535.');
        }
        if ($token === '') {
            throw new InvalidArgumentException('RM01 client auth token must not be empty.');
        }
        if (!is_finite($timeoutSeconds) || $timeoutSeconds < self::MIN_TIMEOUT_SECONDS || $timeoutSeconds > self::MAX_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException('timeoutSeconds must be between ' . self::MIN_TIMEOUT_SECONDS . ' and ' . self::MAX_TIMEOUT_SECONDS . '.');
        }

        $activeLoop = $loop ?? Loop::get();
        $connector = new Connector(['dns' => false, 'timeout' => $timeoutSeconds], $activeLoop);
        /** @var Deferred<array{header: array<string, mixed>, payload: string}> $deferred */
        $deferred = new Deferred();
        $settled = false;
        /** @var ConnectionInterface|null $activeConn */
        $activeConn = null;
        /** @var TimerInterface|null $timer */
        $timer = null;

        $finishError = static function (string $message) use (&$settled, &$activeConn, &$timer, $activeLoop, $deferred, $token): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $activeLoop->cancelTimer($timer);
                $timer = null;
            }
            if ($activeConn !== null) {
                $activeConn->close();
                $activeConn = null;
            }
            $deferred->reject(new RuntimeException(str_replace($token, '[REDACTED]', $message)));
        };

        $finishOk = static function (array $frame) use (&$settled, &$activeConn, &$timer, $activeLoop, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $activeLoop->cancelTimer($timer);
                $timer = null;
            }
            if ($activeConn !== null) {
                $activeConn->close();
                $activeConn = null;
            }
            $deferred->resolve($frame);
        };

        $timer = $activeLoop->addTimer($timeoutSeconds, static function () use ($finishError): void {
            $finishError('RM01 request timed out.');
        });

        try {
            $wire = self::encodeFrame([...$header, 'token' => $token], $payload);
        } catch (Throwable $e) {
            $finishError('Invalid RM01 request frame.');
            return $deferred->promise();
        }

        $connector->connect('tcp://' . self::LOOPBACK_HOST . ':' . $port)->then(
            static function (ConnectionInterface $conn) use (&$settled, &$activeConn, $wire, $finishOk, $finishError): void {
                if ($settled) {
                    $conn->close();
                    return;
                }
                $activeConn = $conn;
                $buffer = '';

                $conn->on('data', static function (string $chunk) use (&$buffer, $finishOk, $finishError): void {
                    $buffer .= $chunk;
                    try {
                        $frames = self::drainFrames($buffer);
                    } catch (Throwable) {
                        $finishError('Invalid RM01 response frame.');
                        return;
                    }
                    if ($frames !== []) {
                        $finishOk($frames[0]);
                    }
                });

                $conn->on('error', static function () use ($finishError): void {
                    $finishError('RM01 connection error.');
                });

                $conn->on('close', static function () use ($finishError): void {
                    $finishError('RM01 peer closed connection early.');
                });

                $conn->write($wire);
            },
            static function () use ($finishError): void {
                $finishError('RM01 connect failed.');
            },
        );

        return $deferred->promise();
    }

    /**
     * @return array{op: string, workload_id: string, schema: string, scope: string, features: list<string>, max_text_length: int, max_timeout_seconds: float}
     */
    public function capabilities(): array
    {
        return [
            'op' => self::WORKLOAD_ID,
            'workload_id' => self::WORKLOAD_ID,
            'schema' => self::RESULT_SCHEMA,
            'scope' => self::CAPABILITY_SCOPE,
            'features' => self::FEATURES,
            'max_text_length' => $this->maxTextLength,
            'max_timeout_seconds' => $this->timeoutSeconds,
        ];
    }

    /**
     * Start listening on a strict loopback 127.0.0.1 RM01 TCP socket.
     */
    public function start(string $listen = '127.0.0.1:0'): string
    {
        if ($this->server !== null) {
            throw new RuntimeException('Mesh translation worker is already listening.');
        }

        $parsed = self::parseLoopbackListen($listen);
        $uri = $parsed['host'] . ':' . $parsed['port'];

        $server = new SocketServer($uri, [], $this->loop);
        $address = $server->getAddress();
        if (!is_string($address) || $address === '') {
            $server->close();
            throw new RuntimeException('Unable to determine bound loopback address.');
        }

        $server->on('connection', function (ConnectionInterface $conn): void {
            $this->handleConnection($conn);
        });

        $this->server = $server;
        $this->boundAddress = $address;
        $this->boundPort = (int) parse_url($address, PHP_URL_PORT);

        return $address;
    }

    public function stop(): void
    {
        if ($this->server !== null) {
            $this->server->close();
            $this->server = null;
        }
        $this->boundAddress = null;
        $this->boundPort = null;
    }

    public function address(): ?string
    {
        return $this->boundAddress;
    }

    public function port(): ?int
    {
        return $this->boundPort;
    }

    /**
     * Validate and dispatch a decoded RM01 request frame.
     *
     * @param array<string, mixed> $header
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public function handleRequest(array $header, string $payload = ''): PromiseInterface
    {
        $providedToken = $header['token'] ?? null;
        if (!is_string($providedToken) || !hash_equals($this->authToken, $providedToken)) {
            return \React\Promise\resolve([
                'header' => ['ok' => false, 'error' => 'unauthorized'],
                'payload' => '',
            ]);
        }

        $op = $header['op'] ?? null;
        if (!is_string($op) || $op === '') {
            return \React\Promise\resolve([
                'header' => ['ok' => false, 'error' => 'missing op'],
                'payload' => '',
            ]);
        }

        if ($op === 'capabilities' || $op === 'health' || $op === 'ping') {
            $reply = ['ok' => true, ...$this->capabilities()];
            return \React\Promise\resolve([
                'header' => $reply,
                'payload' => json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
        }

        if ($op === 'run') {
            $workloadId = $header['workload_id'] ?? null;
            if ($workloadId !== self::WORKLOAD_ID) {
                return \React\Promise\resolve([
                    'header' => ['ok' => false, 'error' => 'unsupported workload_id'],
                    'payload' => '',
                ]);
            }
        } elseif ($op !== self::WORKLOAD_ID) {
            return \React\Promise\resolve([
                'header' => ['ok' => false, 'error' => 'unsupported op'],
                'payload' => '',
            ]);
        }

        try {
            $input = $this->parseTranslateInput($header, $payload);
        } catch (InvalidArgumentException $e) {
            return \React\Promise\resolve([
                'header' => ['ok' => false, 'error' => $e->getMessage()],
                'payload' => '',
            ]);
        }

        try {
            $promise = ($this->translator)($input['text'], $input['source_lang'], $input['target_lang']);
            if (!$promise instanceof PromiseInterface) {
                throw new RuntimeException('translator must return a promise');
            }
        } catch (Throwable) {
            return \React\Promise\resolve([
                'header' => ['ok' => false, 'error' => 'translation failed'],
                'payload' => '',
            ]);
        }

        return timeout($promise, $input['timeout_seconds'], $this->loop)->then(
            function (mixed $outcome) use ($input): array {
                if (!is_array($outcome)) {
                    return [
                        'header' => ['ok' => false, 'error' => 'invalid translator result'],
                        'payload' => '',
                    ];
                }

                $translated = $outcome['translated_text'] ?? null;
                $provider = $outcome['provider'] ?? null;
                $provenance = $outcome['provenance'] ?? $this->defaultProvenance;

                if (!is_string($translated) || trim($translated) === '') {
                    return [
                        'header' => ['ok' => false, 'error' => 'translation provider returned empty output'],
                        'payload' => '',
                    ];
                }
                if (preg_match('//u', $translated) !== 1 || self::utf8Length($translated) > self::MAX_TRANSLATED_TEXT_LENGTH) {
                    return [
                        'header' => ['ok' => false, 'error' => 'translated text exceeds output limit'],
                        'payload' => '',
                    ];
                }
                if (!is_string($provider) || $provider === '') {
                    $provider = 'unknown';
                }
                if ($provenance !== self::PROVENANCE_MEASURED && $provenance !== self::PROVENANCE_SIMULATED) {
                    $provenance = $this->defaultProvenance;
                }

                $response = [
                    'ok' => true,
                    'schema' => self::RESULT_SCHEMA,
                    'translated_text' => $translated,
                    'source_lang' => $input['source_lang'],
                    'target_lang' => $input['target_lang'],
                    'provider' => $provider,
                    'provenance' => $provenance,
                ];

                return [
                    'header' => $response,
                    'payload' => json_encode($response, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ];
            },
            static function (Throwable $e): array {
                $message = $e instanceof \React\Promise\Timer\TimeoutException
                    ? 'translation timed out'
                    : 'translation failed';

                return [
                    'header' => ['ok' => false, 'error' => $message],
                    'payload' => '',
                ];
            },
        );
    }

    private function handleConnection(ConnectionInterface $conn): void
    {
        $buffer = '';
        $handled = false;
        $maxBuffered = self::PREFIX_BYTES + $this->maxHeaderBytes + $this->maxPayloadBytes;

        $idleTimer = $this->loop->addTimer($this->timeoutSeconds, static function () use ($conn, &$handled): void {
            if (!$handled) {
                $handled = true;
                $conn->close();
            }
        });

        $conn->on('close', function () use ($idleTimer): void {
            $this->loop->cancelTimer($idleTimer);
        });

        $conn->on('data', function (string $chunk) use ($conn, &$buffer, &$handled, $maxBuffered, $idleTimer): void {
            if ($handled) {
                return;
            }
            $buffer .= $chunk;
            if (strlen($buffer) > $maxBuffered) {
                $handled = true;
                $this->loop->cancelTimer($idleTimer);
                $conn->close();
                return;
            }

            try {
                $frames = self::drainFrames($buffer, $this->maxHeaderBytes, $this->maxPayloadBytes);
            } catch (Throwable) {
                $handled = true;
                $this->loop->cancelTimer($idleTimer);
                $conn->close();
                return;
            }

            if ($frames === []) {
                return;
            }

            $handled = true;
            $this->loop->cancelTimer($idleTimer);
            $req = $frames[0];

            $this->handleRequest($req['header'], $req['payload'])->then(
                function (array $reply) use ($conn): void {
                    $this->sendReply($conn, $reply['header'], $reply['payload']);
                },
                function () use ($conn): void {
                    $this->sendReply($conn, ['ok' => false, 'error' => 'translation failed'], '');
                },
            );
        });
    }

    /**
     * @param array<string, mixed> $header
     */
    private function sendReply(ConnectionInterface $conn, array $header, string $payload): void
    {
        if (!$conn->isWritable()) {
            return;
        }
        try {
            $wire = self::encodeFrame($header, $payload, $this->maxHeaderBytes, $this->maxPayloadBytes);
        } catch (Throwable) {
            $wire = self::encodeFrame(['ok' => false, 'error' => 'response frame exceeded size limit'], '', $this->maxHeaderBytes, $this->maxPayloadBytes);
        }
        $conn->end($wire);
    }

    /**
     * @param array<string, mixed> $header
     * @return array{text: string, source_lang: string, target_lang: string, timeout_seconds: float}
     */
    private function parseTranslateInput(array $header, string $payload): array
    {
        $input = $header;
        if ($payload !== '') {
            try {
                $decoded = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new InvalidArgumentException('invalid json payload');
            }
            if (!is_array($decoded)) {
                throw new InvalidArgumentException('payload must decode to a json object');
            }
            $input = $decoded;
        }

        $text = $input['text'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            throw new InvalidArgumentException('text must be a non-empty string');
        }
        if (preg_match('//u', $text) !== 1) {
            throw new InvalidArgumentException('text must be valid utf-8');
        }
        if (self::utf8Length($text) > $this->maxTextLength) {
            throw new InvalidArgumentException('text exceeds maximum length');
        }

        $sourceLang = $input['source_lang'] ?? null;
        if (!self::isValidLanguageCode($sourceLang)) {
            throw new InvalidArgumentException('invalid source_lang');
        }

        $targetLang = $input['target_lang'] ?? null;
        if (!self::isValidLanguageCode($targetLang)) {
            throw new InvalidArgumentException('invalid target_lang');
        }

        $timeout = $this->timeoutSeconds;
        if (array_key_exists('timeout_seconds', $input)) {
            $rawTimeout = $input['timeout_seconds'];
            if (!is_int($rawTimeout) && !is_float($rawTimeout)) {
                throw new InvalidArgumentException('invalid timeout_seconds');
            }
            $candidate = (float) $rawTimeout;
            if (!is_finite($candidate) || $candidate <= 0.0) {
                throw new InvalidArgumentException('invalid timeout_seconds');
            }
            $timeout = max(self::MIN_TIMEOUT_SECONDS, min($candidate, $this->timeoutSeconds));
        }

        return [
            'text' => $text,
            'source_lang' => $sourceLang,
            'target_lang' => $targetLang,
            'timeout_seconds' => $timeout,
        ];
    }

    private static function buildTranslationPrompt(string $text, string $sourceLang, string $targetLang): string
    {
        return "Translate the following text from {$sourceLang} to {$targetLang}. "
            . "Return only the translated text with no extra commentary.\n\n"
            . $text;
    }

    private static function assertValidProvenance(string $provenance): void
    {
        if ($provenance !== self::PROVENANCE_MEASURED && $provenance !== self::PROVENANCE_SIMULATED) {
            throw new InvalidArgumentException('provenance must be "measured" or "simulated".');
        }
    }

    private static function utf8Length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $count = preg_match_all('/./us', $value);
        return is_int($count) ? $count : strlen($value);
    }

    private static function writeAtomic(string $path, string $contents, int $mode): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $posix = PHP_OS_FAMILY !== 'Windows';
        $oldUmask = $posix ? umask(0o077) : null;
        try {
            if (@file_put_contents($tmp, $contents, LOCK_EX) !== strlen($contents)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot write ' . basename($path) . '.');
            }
            if ($posix) {
                @chmod($tmp, $mode);
            }
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot replace ' . basename($path) . '.');
            }
        } finally {
            if ($oldUmask !== null) {
                umask($oldUmask);
            }
        }
    }
}
