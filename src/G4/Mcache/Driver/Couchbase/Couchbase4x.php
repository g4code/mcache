<?php

namespace G4\Mcache\Driver\Couchbase;

use Couchbase\BucketInterface;
use Couchbase\Cluster;
use Couchbase\ClusterOptions;
use Couchbase\GetOptions;
use Couchbase\ReplaceOptions;
use Couchbase\UpsertOptions;
use G4\Mcache\SerializeTranscoder;

/**
 * Couchbase PHP SDK 4.x driver.
 *
 * All SDK 4 timeouts are in milliseconds. The legacy `timeout` option stays in
 * microseconds (its meaning in the 1.x/2.x drivers: KV operation timeout) and is
 * converted here.
 *
 * When the cluster cannot be reached, the failure is remembered (static, so for the
 * rest of the request in php-fpm, or across jobs in a long running CLI process) for
 * `retry_after` seconds, so following calls return false immediately instead of
 * waiting for another bootstrap timeout.
 */
class Couchbase4x implements CouchbaseInterface
{
    public const OPTION_KV_TIMEOUT        = 'kv_timeout';        // ms
    public const OPTION_CONNECT_TIMEOUT   = 'connect_timeout';   // ms
    public const OPTION_BOOTSTRAP_TIMEOUT = 'bootstrap_timeout'; // ms
    public const OPTION_RETRY_AFTER       = 'retry_after';       // seconds, 0 disables

    public const DEFAULT_BOOTSTRAP_TIMEOUT_MS = 3000;
    public const DEFAULT_RETRY_AFTER_SECONDS  = 10;

    private const MICROSECONDS_IN_MILLISECOND = 1000;

    /**
     * Unix timestamps of the last failed connect, keyed by connection.
     * Static so it is shared by every instance in the process.
     *
     * @var array<string, float>
     */
    private static array $failedAt = [];

    private ?BucketInterface $clientBucket = null;

    /**
     * @var callable(string, ClusterOptions): \Couchbase\ClusterInterface
     */
    private $clusterFactory;

    /**
     * @param array<string> $servers
     * @param int $timeout legacy KV operation timeout in microseconds
     * @param array<string, int|float|string> $options kv_timeout, connect_timeout, bootstrap_timeout (ms),
     *                                                  retry_after (s)
     * @param callable|null $clusterFactory fn(string $connectionString, ClusterOptions $options): ClusterInterface
     */
    public function __construct(
        private readonly array $servers,
        private readonly string $user,
        private readonly string $pass,
        private readonly string $bucket,
        private readonly bool $persistent,
        private readonly int $timeout,
        private readonly array $options = [],
        ?callable $clusterFactory = null
    ) {
        $this->clusterFactory = $clusterFactory
            ?? static fn(string $connectionString, ClusterOptions $options) => new Cluster($connectionString, $options);
    }

    public function delete($key)
    {
        $bucket = $this->clientFactory();
        if ($bucket === null) {
            return false;
        }
        try {
            return $bucket->defaultCollection()->remove($key)->cas();
        } catch (\Exception $e) {
            return false;
        }
    }

    public function get($key)
    {
        $bucket = $this->clientFactory();
        if ($bucket === null) {
            return false;
        }
        $options = new GetOptions();
        $options->transcoder(new SerializeTranscoder());
        try {
            return $bucket->defaultCollection()->get($key, $options)->content();
        } catch (\Exception $e) {
            return false;
        }
    }

    public function replace($key, $value, $expiration)
    {
        $bucket = $this->clientFactory();
        if ($bucket === null) {
            return false;
        }
        $replaceOptions = (new ReplaceOptions())
            ->expiry($expiration);
        $replaceOptions->transcoder(new SerializeTranscoder());
        try {
            return $bucket->defaultCollection()->replace($key, $value, $replaceOptions)->cas();
        } catch (\Exception $e) {
            return false;
        }
    }

    public function set($key, $value, $expiration)
    {
        $bucket = $this->clientFactory();
        if ($bucket === null) {
            return false;
        }
        $upsertOptions = (new UpsertOptions())
            ->expiry($expiration)
            ->transcoder(new SerializeTranscoder());
        try {
            return $bucket->defaultCollection()->upsert($key, $value, $upsertOptions)->cas();
        } catch (\Exception $e) {
            return false;
        }
    }

    public function buildClusterOptions(): ClusterOptions
    {
        $clusterOptions = new ClusterOptions();
        $clusterOptions->credentials($this->user, $this->pass);
        $clusterOptions->keyValueTimeout($this->kvTimeoutMs());
        $clusterOptions->bootstrapTimeout(
            $this->positiveIntOption(self::OPTION_BOOTSTRAP_TIMEOUT) ?? self::DEFAULT_BOOTSTRAP_TIMEOUT_MS
        );
        $connectTimeout = $this->positiveIntOption(self::OPTION_CONNECT_TIMEOUT);
        if ($connectTimeout !== null) {
            $clusterOptions->connectTimeout($connectTimeout);
        }
        return $clusterOptions;
    }

    private function clientFactory(): ?BucketInterface
    {
        if ($this->clientBucket !== null) {
            return $this->clientBucket;
        }
        if ($this->isInRetryWindow()) {
            return null;
        }
        $this->connect();
        return $this->clientBucket;
    }

    private function connect(): void
    {
        $connectionString = $this->connectionString();
        try {
            $cluster = ($this->clusterFactory)($connectionString, $this->buildClusterOptions());
        } catch (\Exception $e) {
            $this->connectFailed(sprintf(
                'Could not connect to couchbase cluster %s, bucket %s, message: %s',
                $connectionString,
                $this->bucket,
                $e->getMessage()
            ));
            return;
        }

        try {
            // SDK 4 opens the bucket right away: throws BucketNotFoundException, AuthenticationFailureException, ...
            $this->clientBucket = $cluster->bucket($this->bucket);
        } catch (\Exception $e) {
            $this->connectFailed(sprintf(
                'Could not open couchbase bucket %s on cluster %s, message: %s',
                $this->bucket,
                $connectionString,
                $e->getMessage()
            ));
            return;
        }

        unset(self::$failedAt[$this->connectionKey()]);
    }

    private function connectFailed(string $message): void
    {
        self::$failedAt[$this->connectionKey()] = microtime(true);
        trigger_error($message, E_USER_WARNING);
    }

    private function isInRetryWindow(): bool
    {
        $failedAt = self::$failedAt[$this->connectionKey()] ?? null;
        if ($failedAt === null) {
            return false;
        }
        return microtime(true) - $failedAt < $this->retryAfterSeconds();
    }

    private function kvTimeoutMs(): int
    {
        return $this->positiveIntOption(self::OPTION_KV_TIMEOUT)
            ?? max(1, intdiv($this->timeout, self::MICROSECONDS_IN_MILLISECOND));
    }

    private function retryAfterSeconds(): float
    {
        $retryAfter = $this->options[self::OPTION_RETRY_AFTER] ?? null;
        return is_numeric($retryAfter)
            ? max(0.0, (float) $retryAfter)
            : (float) self::DEFAULT_RETRY_AFTER_SECONDS;
    }

    private function positiveIntOption(string $name): ?int
    {
        $value = $this->options[$name] ?? null;
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private function connectionString(): string
    {
        return 'couchbase://' . implode(',', $this->servers);
    }

    private function connectionKey(): string
    {
        return $this->connectionString() . '|' . $this->bucket . '|' . $this->user;
    }
}
