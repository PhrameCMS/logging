<?php

declare(strict_types=1);

namespace PhrameCms\Logging\Tests\Processor;

use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Logging\Config\LogFormat;
use PhrameCms\Logging\Processor\AmbientContextProcessor;
use PhrameCms\Logging\Processor\SecretRedactionProcessor;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class SecretRedactionProcessorTest extends TestCase
{
    public function testPreInterpolationRedactionPreventsPlaceholderSecretLeakIntoMessage(): void
    {
        $redactor = new SecretRedactionProcessor();
        $psr = new PsrLogMessageProcessor();

        $record = new LogRecord(
            datetime: new DateTimeImmutable('2026-12-13T12:00:00.000000+00:00'),
            channel: 'user',
            level: Level::Warning,
            message: 'Login failed for {username} with {password} and prefix {token_prefix}',
            context: [
                'username' => 'alice',
                'password' => 'SuperSecretPassword!',
                'token_prefix' => 'phr_abc1',
            ],
        );

        // Pre-interpolation redaction -> PSR-3 interpolation -> Final redaction
        $processed = $redactor($psr($redactor($record)));

        self::assertSame('Login failed for alice with [REDACTED] and prefix phr_abc1', $processed->message);
        self::assertSame('[REDACTED]', $processed->context['password']);
        self::assertSame('phr_abc1', $processed->context['token_prefix']);
        self::assertStringNotContainsString('SuperSecretPassword!', $processed->message);
    }

    public function testRedactsSensitiveKeysNestedArraysDsnBearerBasicAndPreservesSafeKeys(): void
    {
        $redactor = new SecretRedactionProcessor();

        $record = new LogRecord(
            datetime: new DateTimeImmutable('2026-12-13T12:00:00.000000+00:00'),
            channel: 'app',
            level: Level::Error,
            message: 'Failed connecting to pgsql://admin:MyDbP4ss@10.0.0.5:5432/cms with Bearer sample.header.sig',
            context: [
                'api_key' => 'dummy-key-value',
                'X-Api-Key' => 'dummy-header-key',
                'api-key' => 'dummy-hyphen-key',
                'session-id' => 'dummy-session-val',
                'private-key' => 'dummy-priv-val',
                'credit-card' => '4111-1111-1111-1111',
                'authorization' => 'Basic dXNlcjpwYXNz',
                'token_id' => 'tok-42',
                'token-id' => 'tok-44',
                'tokenid' => 'tok-43',
                'token_prefix' => 'phr_1234',
                'token-prefix' => 'phr_9999',
                'tokenprefix' => 'phr_5678',
                'raw_token' => 'dummy-token-value',
                'nested' => [
                    'cookie' => 'PHPSESSID=xyz',
                    'csrf_token' => 'csrf123',
                    'safe' => 'Basic dXNlcjpwYXNz',
                    'connection_info' => 'mysql://root:r00tpass@127.0.0.1:3306/app',
                    'redis_info' => 'redis://:redispass@127.0.0.1:6379/0',
                    'dsn_url' => 'mysql://root:r00tpass@127.0.0.1:3306/app',
                ],
                'enum' => LogFormat::Json,
                'date' => new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
                'obj' => new stdClass(),
                'stringable' => new class implements \Stringable {
                    public function __toString(): string
                    {
                        return 'Header Bearer hidden.tok.val';
                    }
                },
                'empty' => '',
            ],
            extra: [
                'session_id' => 'sess_secret_99',
                'correlation_id' => 'corr-1',
            ],
        );

        $processed = $redactor($record);

        self::assertSame(
            'Failed connecting to pgsql://admin:[REDACTED]@10.0.0.5:5432/cms with Bearer [REDACTED]',
            $processed->message,
        );
        self::assertSame('[REDACTED]', $processed->context['api_key']);
        self::assertSame('[REDACTED]', $processed->context['X-Api-Key']);
        self::assertSame('[REDACTED]', $processed->context['api-key']);
        self::assertSame('[REDACTED]', $processed->context['session-id']);
        self::assertSame('[REDACTED]', $processed->context['private-key']);
        self::assertSame('[REDACTED]', $processed->context['credit-card']);
        self::assertSame('[REDACTED]', $processed->context['authorization']);
        self::assertSame('tok-42', $processed->context['token_id']);
        self::assertSame('tok-44', $processed->context['token-id']);
        self::assertSame('tok-43', $processed->context['tokenid']);
        self::assertSame('phr_1234', $processed->context['token_prefix']);
        self::assertSame('phr_9999', $processed->context['token-prefix']);
        self::assertSame('phr_5678', $processed->context['tokenprefix']);
        self::assertSame('[REDACTED]', $processed->context['raw_token']);
        self::assertIsArray($processed->context['nested']);
        self::assertSame('[REDACTED]', $processed->context['nested']['cookie']);
        self::assertSame('[REDACTED]', $processed->context['nested']['csrf_token']);
        self::assertSame('Basic [REDACTED]', $processed->context['nested']['safe']);
        self::assertSame('mysql://root:[REDACTED]@127.0.0.1:3306/app', $processed->context['nested']['connection_info']);
        self::assertSame('redis://:[REDACTED]@127.0.0.1:6379/0', $processed->context['nested']['redis_info']);
        self::assertSame('[REDACTED]', $processed->context['nested']['dsn_url']);
        self::assertSame('json', $processed->context['enum']);
        self::assertSame('2026-12-13T12:00:00+00:00', $processed->context['date']);
        self::assertSame('[object stdClass]', $processed->context['obj']);
        self::assertSame('Header Bearer [REDACTED]', $processed->context['stringable']);
        self::assertSame('', $processed->context['empty']);
        self::assertSame('[REDACTED]', $processed->extra['session_id']);
        self::assertSame('corr-1', $processed->extra['correlation_id']);
        self::assertFalse(SecretRedactionProcessor::isSensitiveKey(''));
        self::assertFalse(SecretRedactionProcessor::isSensitiveKey('   '));
        self::assertTrue(SecretRedactionProcessor::isSensitiveKey('  USER_PASSWORD  '));
    }

    public function testNormalizesAndScrubsExceptionsAndCapsNestingDepth(): void
    {
        $redactor = new SecretRedactionProcessor();

        $inner = new RuntimeException('Auth failed: Bearer secret.jwt.token');
        $outer = new RuntimeException('Cannot reach pgsql://u:p4ssw0rd@db:5432/phrame', 0, $inner);

        $deep = 'leaf';
        for ($i = 0; $i < 12; ++$i) {
            $deep = ['level_' . $i => $deep];
        }

        $record = new LogRecord(
            datetime: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            channel: 'database',
            level: Level::Error,
            message: 'Query failed',
            context: [
                'exception' => $outer,
                'deep' => $deep,
            ],
        );

        $processed = $redactor($record);

        self::assertIsArray($processed->context['exception']);
        self::assertSame(RuntimeException::class, $processed->context['exception']['class']);
        self::assertSame('Cannot reach pgsql://u:[REDACTED]@db:5432/phrame', $processed->context['exception']['message']);
        self::assertIsArray($processed->context['exception']['trace']);
        self::assertLessThanOrEqual(SecretRedactionProcessor::MAX_TRACE_FRAMES, count($processed->context['exception']['trace']));
        self::assertIsArray($processed->context['exception']['previous']);
        self::assertSame('Auth failed: Bearer [REDACTED]', $processed->context['exception']['previous']['message']);

        $encodedDeep = json_encode($processed->context['deep'], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('[MAX_DEPTH]', $encodedDeep);
        self::assertTrue($processed->extra['_truncated'] ?? false);

        // Deep (>25 frame) stack trace also sets _truncated and caps at MAX_TRACE_FRAMES
        $deepException = self::buildDeepException(30);
        $traceProcessed = $redactor(new LogRecord(
            datetime: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            channel: 'app',
            level: Level::Error,
            message: 'deep trace',
            context: ['exception' => $deepException],
        ));
        self::assertIsArray($traceProcessed->context['exception']);
        self::assertIsArray($traceProcessed->context['exception']['trace']);
        self::assertCount(SecretRedactionProcessor::MAX_TRACE_FRAMES, $traceProcessed->context['exception']['trace']);
        self::assertTrue($traceProcessed->extra['_truncated'] ?? false);
    }

    private static function buildDeepException(int $remaining): RuntimeException
    {
        if ($remaining <= 0) {
            return new RuntimeException('deep-stack-failure');
        }

        return self::buildDeepException($remaining - 1);
    }

    public function testAmbientContextProcessorMergesWithoutOverwritingExplicitExtra(): void
    {
        $store = new AmbientLogContextStore();
        $store->set('correlation_id', 'corr-ambient');
        $store->set('transport', 'http');
        $store->set('actor_id', 'user:1');

        $processor = new AmbientContextProcessor($store);

        $record = new LogRecord(
            datetime: new DateTimeImmutable('2026-12-13T12:00:00+00:00'),
            channel: 'routing',
            level: Level::Info,
            message: 'Request handled',
            extra: ['correlation_id' => 'corr-explicit'],
        );

        $processed = $processor($record);

        self::assertSame('corr-explicit', $processed->extra['correlation_id']);
        self::assertSame('http', $processed->extra['transport']);
        self::assertSame('user:1', $processed->extra['actor_id']);
    }
}
