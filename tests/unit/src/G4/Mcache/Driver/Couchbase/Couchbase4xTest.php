<?php

use Couchbase\BucketInterface;
use Couchbase\ClusterInterface;
use Couchbase\ClusterOptions;
use Couchbase\CollectionInterface;
use Couchbase\Exception\AuthenticationFailureException;
use Couchbase\Exception\BucketNotFoundException;
use Couchbase\Exception\UnambiguousTimeoutException;
use Couchbase\GetResult;
use Couchbase\MutationResult;
use G4\Mcache\Driver\Couchbase;
use G4\Mcache\Driver\Couchbase\Couchbase4x;

class Couchbase4xTest extends \PHPUnit\Framework\TestCase
{
    private const SERVERS = ['cb01.local', 'cb02.local'];

    /**
     * @var string[]
     */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->warnings = [];
        set_error_handler(function (int $errno, string $errstr): bool {
            $this->warnings[] = $errstr;
            return true;
        }, E_USER_WARNING);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public function testLegacyTimeoutInMicrosecondsBecomesKvTimeoutInMilliseconds(): void
    {
        $exported = $this->driver(timeout: 100000)->buildClusterOptions()->export();

        $this->assertSame(100, $exported['keyValueTimeout']);
    }

    public function testKvTimeoutOptionOverridesLegacyTimeout(): void
    {
        $exported = $this->driver(timeout: 100000, options: ['kv_timeout' => 750])->buildClusterOptions()->export();

        $this->assertSame(750, $exported['keyValueTimeout']);
    }

    public function testLegacyTimeoutBelowOneMillisecondIsRoundedUpToOne(): void
    {
        $exported = $this->driver(timeout: 500)->buildClusterOptions()->export();

        $this->assertSame(1, $exported['keyValueTimeout']);
    }

    public function testDefaultsLeaveConnectTimeoutToSdkAndShortenBootstrapTimeout(): void
    {
        $exported = $this->driver()->buildClusterOptions()->export();

        $this->assertNull($exported['connectTimeout']);
        $this->assertSame(Couchbase4x::DEFAULT_BOOTSTRAP_TIMEOUT_MS, $exported['bootstrapTimeout']);
    }

    public function testConnectAndBootstrapTimeoutOptionsAreApplied(): void
    {
        $exported = $this->driver(options: ['connect_timeout' => '1500', 'bootstrap_timeout' => '2000'])
            ->buildClusterOptions()
            ->export();

        $this->assertSame(1500, $exported['connectTimeout']);
        $this->assertSame(2000, $exported['bootstrapTimeout']);
    }

    public function testEmptyOrInvalidOptionsFallBackToDefaults(): void
    {
        $exported = $this->driver(options: ['connect_timeout' => '', 'bootstrap_timeout' => 'null', 'kv_timeout' => 0])
            ->buildClusterOptions()
            ->export();

        $this->assertNull($exported['connectTimeout']);
        $this->assertSame(Couchbase4x::DEFAULT_BOOTSTRAP_TIMEOUT_MS, $exported['bootstrapTimeout']);
        $this->assertSame(500, $exported['keyValueTimeout']);
    }

    public function testFailedConnectReturnsFalseAndTriggersOneWarning(): void
    {
        $calls = 0;
        $driver = $this->driver(clusterFactory: $this->failingFactory($calls));

        $this->assertFalse($driver->get('key'));
        $this->assertSame(1, $calls);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString(
            'Could not connect to couchbase cluster couchbase://cb01.local,cb02.local',
            $this->warnings[0]
        );
        $this->assertStringContainsString('unambiguous_timeout', $this->warnings[0]);
    }

    public function testMissingBucketTriggersBucketWarningAndIsNotRetriedWithinRetryWindow(): void
    {
        $calls = 0;
        $bucket = $this->uniqueBucket();
        $driver = $this->driver(
            bucket: $bucket,
            clusterFactory: $this->bucketFailingFactory($calls, new BucketNotFoundException('bucket_not_found (10)'))
        );

        $this->assertFalse($driver->get('key'));
        $this->assertFalse($driver->set('key', 'value', 60));

        $this->assertSame(1, $calls);
        $this->assertSame(
            ["Could not open couchbase bucket {$bucket} on cluster couchbase://cb01.local,cb02.local, "
                . 'message: bucket_not_found (10)'],
            $this->warnings
        );
    }

    public function testBucketAccessDeniedTriggersBucketWarning(): void
    {
        $calls = 0;
        $bucket = $this->uniqueBucket();
        $driver = $this->driver(
            bucket: $bucket,
            clusterFactory: $this->bucketFailingFactory(
                $calls,
                new AuthenticationFailureException('authentication_failure (6)')
            )
        );

        $this->assertFalse($driver->delete('key'));

        $this->assertCount(1, $this->warnings);
        $this->assertStringStartsWith("Could not open couchbase bucket {$bucket} on cluster ", $this->warnings[0]);
        $this->assertStringEndsWith('message: authentication_failure (6)', $this->warnings[0]);
    }

    public function testClusterFailureMessageDiffersFromBucketFailureMessage(): void
    {
        $bucket = $this->uniqueBucket();
        $this->driver(bucket: $bucket)->get('key');

        $this->assertSame(
            ["Could not connect to couchbase cluster couchbase://cb01.local,cb02.local, bucket {$bucket}, "
                . 'message: unambiguous_timeout (14)'],
            $this->warnings
        );
    }

    public function testFailedConnectIsNotRetriedWithinRetryWindow(): void
    {
        $calls = 0;
        $driver = $this->driver(clusterFactory: $this->failingFactory($calls));

        $this->assertFalse($driver->get('key'));
        $this->assertFalse($driver->set('key', 'value', 60));
        $this->assertFalse($driver->replace('key', 'value', 60));
        $this->assertFalse($driver->delete('key'));

        $this->assertSame(1, $calls);
        $this->assertCount(1, $this->warnings);
    }

    public function testFailureIsSharedBetweenInstancesWithTheSameConnection(): void
    {
        $calls = 0;
        $bucket = $this->uniqueBucket();

        $this->driver(bucket: $bucket, clusterFactory: $this->failingFactory($calls))->get('key');
        $this->driver(bucket: $bucket, clusterFactory: $this->failingFactory($calls))->get('key');

        $this->assertSame(1, $calls);
    }

    public function testConnectIsRetriedAfterRetryWindowExpires(): void
    {
        $calls = 0;
        $driver = $this->driver(options: ['retry_after' => 0.05], clusterFactory: $this->failingFactory($calls));

        $driver->get('key');
        usleep(60000);
        $driver->get('key');

        $this->assertSame(2, $calls);
        $this->assertCount(2, $this->warnings);
    }

    public function testZeroRetryAfterDisablesRetryWindow(): void
    {
        $calls = 0;
        $driver = $this->driver(options: ['retry_after' => 0], clusterFactory: $this->failingFactory($calls));

        $driver->get('key');
        $driver->get('key');

        $this->assertSame(2, $calls);
    }

    public function testSuccessfulConnectClearsFailureAndIsReused(): void
    {
        $bucket = $this->uniqueBucket();
        $failedCalls = 0;
        $noRetryWindow = ['retry_after' => 0];
        $this->driver(bucket: $bucket, options: $noRetryWindow, clusterFactory: $this->failingFactory($failedCalls))
            ->get('key');

        $calls = 0;
        $driver = $this->driver(
            bucket: $bucket,
            options: $noRetryWindow,
            clusterFactory: $this->workingFactory($calls, 'cached-value')
        );

        $this->assertSame('cached-value', $driver->get('key'));
        $this->assertSame('123', $driver->set('key', 'value', 60));
        $this->assertSame(1, $calls);
        $this->assertCount(1, $this->warnings);

        // failure was cleared, so a driver with the default 30s window connects right away
        $afterCalls = 0;
        $this->driver(bucket: $bucket, clusterFactory: $this->workingFactory($afterCalls, 'cached-value'))->get('key');
        $this->assertSame(1, $afterCalls);
    }

    public function testFactoryReceivesConnectionStringAndBuiltOptions(): void
    {
        $received = [];
        $factory = function (string $connectionString, ClusterOptions $options) use (&$received): ClusterInterface {
            $received = [$connectionString, $options->export()];
            throw new UnambiguousTimeoutException('unambiguous_timeout (14)');
        };

        $this->driver(timeout: 100000, options: ['bootstrap_timeout' => 2000], clusterFactory: $factory)->get('key');

        $this->assertSame('couchbase://cb01.local,cb02.local', $received[0]);
        $this->assertSame(100, $received[1]['keyValueTimeout']);
        $this->assertSame(2000, $received[1]['bootstrapTimeout']);
    }

    public function testCouchbaseDriverPassesSdk4OptionsToCouchbase4x(): void
    {
        $driver = (new Couchbase())->setOptions([
            'servers'           => ['cb01.local', '', null],
            'bucket'            => 'bucket',
            'user'              => 'user',
            'pass'              => 'pass',
            'timeout'           => 100000,
            'kv_timeout'        => 250,
            'connect_timeout'   => 1500,
            'bootstrap_timeout' => 2000,
            'retry_after'       => 10,
            'unknown'           => 'ignored',
        ]);

        $connect = new \ReflectionMethod(Couchbase::class, 'connect');
        $couchbase4x = $connect->invoke($driver);
        $this->assertInstanceOf(Couchbase4x::class, $couchbase4x);

        $exported = $couchbase4x->buildClusterOptions()->export();
        $this->assertSame(250, $exported['keyValueTimeout']);
        $this->assertSame(1500, $exported['connectTimeout']);
        $this->assertSame(2000, $exported['bootstrapTimeout']);
    }

    private function driver(
        int $timeout = 500000,
        array $options = [],
        ?callable $clusterFactory = null,
        ?string $bucket = null
    ): Couchbase4x {
        return new Couchbase4x(
            self::SERVERS,
            'user',
            'pass',
            $bucket ?? $this->uniqueBucket(),
            true,
            $timeout,
            $options,
            $clusterFactory ?? $this->failingFactory()
        );
    }

    private function failingFactory(int &$calls = 0): callable
    {
        return function (string $connectionString, ClusterOptions $options) use (&$calls): ClusterInterface {
            $calls++;
            throw new UnambiguousTimeoutException('unambiguous_timeout (14)');
        };
    }

    private function bucketFailingFactory(int &$calls, \Exception $exception): callable
    {
        $cluster = $this->createMock(ClusterInterface::class);
        $cluster->method('bucket')->willThrowException($exception);

        return function () use (&$calls, $cluster): ClusterInterface {
            $calls++;
            return $cluster;
        };
    }

    private function workingFactory(int &$calls, string $content): callable
    {
        $getResult = $this->createMock(GetResult::class);
        $getResult->method('content')->willReturn($content);
        $mutationResult = $this->createMock(MutationResult::class);
        $mutationResult->method('cas')->willReturn('123');

        $collection = $this->createMock(CollectionInterface::class);
        $collection->method('get')->willReturn($getResult);
        $collection->method('upsert')->willReturn($mutationResult);

        $bucket = $this->createMock(BucketInterface::class);
        $bucket->method('defaultCollection')->willReturn($collection);

        $cluster = $this->createMock(ClusterInterface::class);
        $cluster->method('bucket')->willReturn($bucket);

        return function () use (&$calls, $cluster): ClusterInterface {
            $calls++;
            return $cluster;
        };
    }

    private function uniqueBucket(): string
    {
        return 'bucket_' . bin2hex(random_bytes(6));
    }
}
