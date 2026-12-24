<?php

declare(strict_types=1);

namespace VzgCoders\AiRouter\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\Async;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use RuntimeException;
use VzgCoders\AiRouter\Evaluation\Evaluator;
use VzgCoders\AiRouter\Mesh\MeshTranslationWorker;
use VzgCoders\AiRouter\Metrics\MetricsStore;
use VzgCoders\AiRouter\Model\ModelInterface;
use VzgCoders\AiRouter\Model\ModelResult;
use VzgCoders\AiRouter\Router;

final class MeshTranslationWorkerTest extends TestCase
{
    private const TEST_TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach (['ipc.json', 'ipc-token', 'metrics.jsonl'] as $file) {
                @unlink($dir . DIRECTORY_SEPARATOR . $file);
            }
            @rmdir($dir);
        }
        $this->tempDirs = [];
    }

    public function testRm01FrameEncodeDecodeAndStreamingDrain(): void
    {
        $header = ['op' => 'ai.translate', 'token' => self::TEST_TOKEN];
        $payload = '{"text":"hello","source_lang":"en","target_lang":"es"}';
        $wire = MeshTranslationWorker::encodeFrame($header, $payload);

        self::assertSame('RM01', substr($wire, 0, 4));
        $lengths = unpack('N2', substr($wire, 4, 8));
        self::assertIsArray($lengths);
        self::assertSame(strlen((string) json_encode($header, JSON_UNESCAPED_SLASHES)), $lengths[1]);
        self::assertSame(strlen($payload), $lengths[2]);

        $decoded = MeshTranslationWorker::decodeSingleFrame($wire);
        self::assertSame($header, $decoded['header']);
        self::assertSame($payload, $decoded['payload']);

        $buffer = substr($wire, 0, 7);
        self::assertSame([], MeshTranslationWorker::drainFrames($buffer));
        $buffer .= substr($wire, 7, 15);
        self::assertSame([], MeshTranslationWorker::drainFrames($buffer));
        $buffer .= substr($wire, 22) . $wire;
        $frames = MeshTranslationWorker::drainFrames($buffer);
        self::assertCount(2, $frames);
        self::assertSame('', $buffer);
        self::assertSame($decoded, $frames[0]);
        self::assertSame($decoded, $frames[1]);
    }

    public function testRm01DecodeRejectsMalformedFrames(): void
    {
        $badMagic = 'RM02' . pack('NN', 2, 0) . '{}';
        try {
            MeshTranslationWorker::decodeSingleFrame($badMagic);
            self::fail('Expected invalid magic to throw.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('magic', strtolower($e->getMessage()));
        }

        $badHeaderLen = 'RM01' . pack('NN', 0, 0);
        try {
            MeshTranslationWorker::decodeSingleFrame($badHeaderLen);
            self::fail('Expected zero header length to throw.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('header length', strtolower($e->getMessage()));
        }

        $badJson = 'RM01' . pack('NN', 5, 0) . '{bad!';
        try {
            MeshTranslationWorker::decodeSingleFrame($badJson);
            self::fail('Expected invalid JSON header to throw.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('json', strtolower($e->getMessage()));
        }

        $wire = MeshTranslationWorker::encodeFrame(['ok' => true], 'x');
        $this->expectException(RuntimeException::class);
        MeshTranslationWorker::decodeSingleFrame($wire . 'extra');
    }

    public function testRejectsNonLoopbackAddresses(): void
    {
        $worker = MeshTranslationWorker::fromRouter(
            $this->makeRouter(['local' => $this->fakeModel('local', true, 'hola')]),
            self::TEST_TOKEN,
            MeshTranslationWorker::PROVENANCE_SIMULATED,
        );

        foreach (['0.0.0.0:0', 'localhost:0', '[::1]:0', '192.0.2.10:9000', 'example.invalid:9000', '127.0.0.1:99999', '127.0.0.1'] as $bad) {
            try {
                MeshTranslationWorker::parseLoopbackListen($bad);
                self::fail("Expected parseLoopbackListen to reject {$bad}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                $worker->start($bad);
                self::fail("Expected start() to reject {$bad}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        foreach (['0.0.0.0', 'localhost', '::1', '192.0.2.10', 'example.invalid'] as $badHost) {
            try {
                MeshTranslationWorker::sendRequest($badHost, 9000, self::TEST_TOKEN, ['op' => 'ping']);
                self::fail("Expected sendRequest() to reject {$badHost}");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testIpcDiscoveryFilesRoundTripAndValidation(): void
    {
        $dir = $this->makeTempDir();
        $info = MeshTranslationWorker::writeIpcDiscoveryFiles($dir, 43210, self::TEST_TOKEN);

        self::assertSame('rigmesh.ipc.v1', $info['schema']);
        self::assertSame('127.0.0.1', $info['host']);
        self::assertSame(43210, $info['port']);
        self::assertStringNotContainsString(self::TEST_TOKEN, (string) file_get_contents($dir . DIRECTORY_SEPARATOR . 'ipc.json'));

        $endpoint = MeshTranslationWorker::readIpcEndpoint($dir);
        self::assertSame('127.0.0.1', $endpoint['host']);
        self::assertSame(43210, $endpoint['port']);
        self::assertSame(self::TEST_TOKEN, $endpoint['token']);

        // Path traversal token_file rejected.
        $badInfo = $info;
        $badInfo['token_file'] = '../ipc-token';
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode($badInfo));
        try {
            MeshTranslationWorker::readIpcEndpoint($dir);
            self::fail('Expected traversal token_file to fail.');
        } catch (RuntimeException) {
            self::addToAssertionCount(1);
        }

        // Non-loopback host rejected.
        $badInfo = $info;
        $badInfo['host'] = '0.0.0.0';
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode($badInfo));
        try {
            MeshTranslationWorker::readIpcEndpoint($dir);
            self::fail('Expected non-loopback host in ipc.json to fail.');
        } catch (RuntimeException) {
            self::addToAssertionCount(1);
        }

        // Non-64-hex token rejected without echoing token contents.
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'ipc.json', json_encode($info));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'ipc-token', 'short-bad-token-secret');
        try {
            MeshTranslationWorker::readIpcEndpoint($dir);
            self::fail('Expected non-64-hex token to fail.');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString('short-bad-token-secret', $e->getMessage());
        }
    }

    public function testTranslateSuccessViaFakeRouterWithFallbackAndNoPromptLogging(): void
    {
        $dir = $this->makeTempDir();
        $metricsPath = $dir . DIRECTORY_SEPARATOR . 'metrics.jsonl';
        $promptBox = new \stdClass();
        $promptBox->value = '';
        $secretPhrase = 'Private phrase for translation 42';

        $router = $this->makeRouter([
            'local' => $this->fakeModel('local', false, ''),
            'claude' => $this->fakeModel('claude', true, '  Frase privada para traducir 42  ', $promptBox),
        ], $metricsPath);

        $worker = MeshTranslationWorker::fromRouter(
            $router,
            self::TEST_TOKEN,
            MeshTranslationWorker::PROVENANCE_SIMULATED,
        );

        $reply = Async\await($worker->handleRequest(
            ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
            (string) json_encode([
                'text' => $secretPhrase,
                'source_lang' => 'en',
                'target_lang' => 'es-MX',
            ]),
        ));

        self::assertTrue($reply['header']['ok']);
        self::assertSame('ai.translate.v1', $reply['header']['schema']);
        self::assertSame('Frase privada para traducir 42', $reply['header']['translated_text']);
        self::assertSame('en', $reply['header']['source_lang']);
        self::assertSame('es-MX', $reply['header']['target_lang']);
        self::assertSame('claude', $reply['header']['provider']);
        self::assertSame('simulated', $reply['header']['provenance']);
        self::assertSame($reply['header'], json_decode($reply['payload'], true));
        self::assertStringContainsString($secretPhrase, $promptBox->value);

        $metrics = (string) file_get_contents($metricsPath);
        self::assertStringNotContainsString($secretPhrase, $metrics);
        self::assertStringNotContainsString('Frase privada', $metrics);
        self::assertStringNotContainsString(self::TEST_TOKEN, $metrics);
    }

    public function testRejectsInvalidTokenLanguageOversizedTextAndBadPayload(): void
    {
        $worker = MeshTranslationWorker::fromRouter(
            $this->makeRouter(['local' => $this->fakeModel('local', true, 'bonjour')]),
            self::TEST_TOKEN,
            MeshTranslationWorker::PROVENANCE_SIMULATED,
        );

        $badToken = Async\await($worker->handleRequest(
            ['op' => 'ai.translate', 'token' => 'wrong-token'],
            (string) json_encode(['text' => 'hello', 'source_lang' => 'en', 'target_lang' => 'fr']),
        ));
        self::assertFalse($badToken['header']['ok']);
        self::assertSame('unauthorized', $badToken['header']['error']);

        $missingToken = Async\await($worker->handleRequest(['op' => 'capabilities']));
        self::assertFalse($missingToken['header']['ok']);
        self::assertSame('unauthorized', $missingToken['header']['error']);

        foreach (['auto', 'e', 'english', 'en-', 'en-123456789', "en\n", 'en;rm', ''] as $badLang) {
            $badSource = Async\await($worker->handleRequest(
                ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
                (string) json_encode(['text' => 'hello', 'source_lang' => $badLang, 'target_lang' => 'fr']),
            ));
            self::assertFalse($badSource['header']['ok'], "Expected source_lang rejection: {$badLang}");
            self::assertSame('invalid source_lang', $badSource['header']['error']);

            $badTarget = Async\await($worker->handleRequest(
                ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
                (string) json_encode(['text' => 'hello', 'source_lang' => 'en', 'target_lang' => $badLang]),
            ));
            self::assertFalse($badTarget['header']['ok'], "Expected target_lang rejection: {$badLang}");
            self::assertSame('invalid target_lang', $badTarget['header']['error']);
        }

        $oversized = Async\await($worker->handleRequest(
            ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
            (string) json_encode(['text' => str_repeat('a', 4097), 'source_lang' => 'en', 'target_lang' => 'fr']),
        ));
        self::assertFalse($oversized['header']['ok']);
        self::assertSame('text exceeds maximum length', $oversized['header']['error']);

        $headerBadUtf8 = Async\await($worker->handleRequest([
            'op' => 'ai.translate',
            'token' => self::TEST_TOKEN,
            'text' => "\xB1\x31",
            'source_lang' => 'en',
            'target_lang' => 'fr',
        ]));
        self::assertFalse($headerBadUtf8['header']['ok']);
        self::assertSame('text must be valid utf-8', $headerBadUtf8['header']['error']);

        $badJson = Async\await($worker->handleRequest(
            ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
            '{not-json',
        ));
        self::assertFalse($badJson['header']['ok']);
        self::assertSame('invalid json payload', $badJson['header']['error']);

        $badTimeout = Async\await($worker->handleRequest(
            ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
            (string) json_encode(['text' => 'hello', 'source_lang' => 'en', 'target_lang' => 'fr', 'timeout_seconds' => -1]),
        ));
        self::assertFalse($badTimeout['header']['ok']);
        self::assertSame('invalid timeout_seconds', $badTimeout['header']['error']);
    }

    public function testLoopbackTcpRoundTripAndRigmeshRunOp(): void
    {
        $loop = new StreamSelectLoop();
        $dir = $this->makeTempDir();
        $worker = MeshTranslationWorker::fromRouter(
            $this->makeRouter(['local' => $this->fakeModel('local', true, 'こんにちは')]),
            self::TEST_TOKEN,
            MeshTranslationWorker::PROVENANCE_SIMULATED,
            loop: $loop,
        );

        $address = $worker->start('127.0.0.1:0');
        $port = $worker->port();
        self::assertIsInt($port);
        self::assertGreaterThan(0, $port);
        self::assertStringStartsWith('tcp://127.0.0.1:', $address);
        MeshTranslationWorker::writeIpcDiscoveryFiles($dir, $port, self::TEST_TOKEN);

        try {
            $caps = $this->awaitOnLoop($loop, MeshTranslationWorker::sendRequestToStateDir($dir, ['op' => 'capabilities'], '', 2.0, $loop));
            self::assertTrue($caps['header']['ok']);
            self::assertSame('ai.translate', $caps['header']['workload_id']);
            self::assertSame('compute', $caps['header']['scope']);
            self::assertSame(['ai_router', 'ollama'], $caps['header']['features']);
            self::assertSame('ai.translate.v1', $caps['header']['schema']);

            // Direct ai.translate op via ipc.json discovery.
            $direct = $this->awaitOnLoop($loop, MeshTranslationWorker::sendRequestToStateDir(
                $dir,
                ['op' => 'ai.translate'],
                (string) json_encode(['text' => 'hello', 'source_lang' => 'en', 'target_lang' => 'ja']),
                2.0,
                $loop,
            ));
            self::assertTrue($direct['header']['ok']);
            self::assertSame('こんにちは', $direct['header']['translated_text']);
            self::assertSame('local', $direct['header']['provider']);
            self::assertSame('simulated', $direct['header']['provenance']);

            // Rigmesh LocalRm01WorkerClient wire format: op=run, workload_id=ai.translate.
            $runReply = $this->awaitOnLoop($loop, MeshTranslationWorker::sendRequest(
                '127.0.0.1',
                $port,
                self::TEST_TOKEN,
                ['op' => 'run', 'workload_id' => 'ai.translate'],
                (string) json_encode(['text' => 'hello', 'source_lang' => 'en', 'target_lang' => 'ja']),
                2.0,
                $loop,
            ));
            self::assertTrue($runReply['header']['ok']);
            self::assertSame('ai.translate.v1', $runReply['header']['schema']);
            self::assertSame('こんにちは', $runReply['header']['translated_text']);

            $badWorkload = $this->awaitOnLoop($loop, MeshTranslationWorker::sendRequest(
                '127.0.0.1',
                $port,
                self::TEST_TOKEN,
                ['op' => 'run', 'workload_id' => 'other.op'],
                '',
                2.0,
                $loop,
            ));
            self::assertFalse($badWorkload['header']['ok']);
            self::assertSame('unsupported workload_id', $badWorkload['header']['error']);

            $unauthorized = $this->awaitOnLoop($loop, MeshTranslationWorker::sendRequest(
                '127.0.0.1',
                $port,
                'deadbeef',
                ['op' => 'capabilities'],
                '',
                2.0,
                $loop,
            ));
            self::assertFalse($unauthorized['header']['ok']);
            self::assertSame('unauthorized', $unauthorized['header']['error']);

            // Fragmented RM01 request across two TCP writes.
            $wire = MeshTranslationWorker::encodeFrame(
                ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
                (string) json_encode(['text' => 'hello', 'source_lang' => 'en', 'target_lang' => 'ja']),
            );
            $connector = new \React\Socket\Connector(['dns' => false, 'timeout' => 2.0], $loop);
            $fragDeferred = new Deferred();
            $connector->connect("tcp://127.0.0.1:{$port}")->then(
                static function (\React\Socket\ConnectionInterface $conn) use ($wire, $loop, $fragDeferred): void {
                    $buf = '';
                    $conn->on('data', static function (string $chunk) use (&$buf, $fragDeferred): void {
                        $buf .= $chunk;
                        $frames = MeshTranslationWorker::drainFrames($buf);
                        if ($frames !== []) {
                            $fragDeferred->resolve($frames[0]);
                        }
                    });
                    $conn->write(substr($wire, 0, 5));
                    $loop->addTimer(0.02, static function () use ($conn, $wire): void {
                        $conn->write(substr($wire, 5));
                    });
                },
                static fn(\Throwable $e) => $fragDeferred->reject($e),
            );
            $fragReply = $this->awaitOnLoop($loop, $fragDeferred->promise());
            self::assertTrue($fragReply['header']['ok']);
            self::assertSame('こんにちは', $fragReply['header']['translated_text']);
        } finally {
            $worker->stop();
        }
    }

    public function testEnforcesTranslationTimeout(): void
    {
        $loop = new StreamSelectLoop();
        $worker = new MeshTranslationWorker(
            self::TEST_TOKEN,
            static function (): PromiseInterface {
                $deferred = new Deferred();
                return $deferred->promise();
            },
            MeshTranslationWorker::PROVENANCE_SIMULATED,
            timeoutSeconds: 0.15,
            loop: $loop,
        );

        $reply = $this->awaitOnLoop($loop, $worker->handleRequest(
            ['op' => 'ai.translate', 'token' => self::TEST_TOKEN],
            (string) json_encode(['text' => 'hello', 'source_lang' => 'en', 'target_lang' => 'de']),
        ));

        self::assertFalse($reply['header']['ok']);
        self::assertSame('translation timed out', $reply['header']['error']);
    }

    public function testCliRejectsNonLoopbackAndMissingAuth(): void
    {
        $bin = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'ai-router-mesh-worker';
        $php = PHP_BINARY;

        $helpOut = [];
        $helpCode = 1;
        exec(escapeshellarg($php) . ' ' . escapeshellarg($bin) . ' --help', $helpOut, $helpCode);
        self::assertSame(0, $helpCode);
        self::assertStringContainsString('ai-router-mesh-worker', implode("\n", $helpOut));

        $noAuthCode = 0;
        $noAuthOut = [];
        exec(escapeshellarg($php) . ' ' . escapeshellarg($bin) . ' --listen 127.0.0.1:0 2>&1', $noAuthOut, $noAuthCode);
        self::assertSame(2, $noAuthCode);

        $dir = $this->makeTempDir();
        $badListenCode = 0;
        $badListenOut = [];
        exec(
            escapeshellarg($php) . ' ' . escapeshellarg($bin) . ' --listen 0.0.0.0:0 --state-dir ' . escapeshellarg($dir) . ' 2>&1',
            $badListenOut,
            $badListenCode,
        );
        self::assertSame(2, $badListenCode);
        self::assertStringContainsString('127.0.0.1', implode("\n", $badListenOut));
    }

    /**
     * @param array<string, ModelInterface> $models
     */
    private function makeRouter(array $models, ?string $metricsPath = null): Router
    {
        $path = $metricsPath ?? ($this->makeTempDir() . DIRECTORY_SEPARATOR . 'metrics.jsonl');
        return new Router($models, null, new Evaluator(null), new MetricsStore($path), true, 0.8, 3);
    }

    private function fakeModel(string $name, bool $succeeds, string $content, ?\stdClass $promptBox = null): ModelInterface
    {
        return new class ($name, $succeeds, $content, $promptBox) implements ModelInterface {
            public function __construct(
                private readonly string $id,
                private readonly bool $succeeds,
                private readonly string $content,
                private readonly ?\stdClass $promptBox,
            ) {}

            public function name(): string
            {
                return $this->id;
            }

            public function complete(string $prompt, string $systemPrompt = '', ?string $workdir = null): PromiseInterface
            {
                if ($this->promptBox !== null) {
                    $this->promptBox->value = $prompt;
                }
                return \React\Promise\resolve(
                    $this->succeeds
                        ? new ModelResult($this->id, $this->content, 0.005, true)
                        : new ModelResult($this->id, '', 0.005, false, "{$this->id} failed"),
                );
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function awaitOnLoop(StreamSelectLoop $loop, PromiseInterface $promise): array
    {
        $resolved = false;
        $value = null;
        $error = null;
        $timer = $loop->addTimer(5.0, static function () use ($loop, &$error): void {
            $error = new RuntimeException('Test loop await timed out.');
            $loop->stop();
        });

        $promise->then(
            static function (mixed $v) use ($loop, $timer, &$resolved, &$value): void {
                $loop->cancelTimer($timer);
                $resolved = true;
                $value = $v;
                $loop->stop();
            },
            static function (\Throwable $e) use ($loop, $timer, &$error): void {
                $loop->cancelTimer($timer);
                $error = $e;
                $loop->stop();
            },
        );

        $loop->run();

        if ($error !== null) {
            throw $error;
        }
        if (!$resolved || !is_array($value)) {
            throw new RuntimeException('Promise did not resolve to an array.');
        }

        return $value;
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai-router-mesh-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700, true);
        $this->tempDirs[] = $dir;
        return $dir;
    }
}
