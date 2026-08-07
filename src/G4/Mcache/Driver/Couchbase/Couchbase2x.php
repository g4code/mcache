<?php

namespace G4\Mcache\Driver\Couchbase;

/**
 * @psalm-suppress PropertyNotSetInConstructor
 * @psalm-suppress UndefinedDocblockClass
 */
class Couchbase2x implements CouchbaseInterface
{

    /**
     * @var \CouchbaseCluster
     */
    private $clientCluster;

    /**
     * @var \CouchbaseBucket
     */
    private $clientBucket;

    /**
     * @var array
     */
    private $servers;

    /**
     * @var string
     */
    private $user;

    /**
     * @var string
     */
    private $pass;

    /**
     * @var string
     */
    private $bucket;

    /**
     * @var int
     */
    private $timeout;

    /**
     * @var bool
     */
    private $tcpKeepalive;

    /**
     * @var bool
     */
    private $dnssrv;

    /**
     * @param array  $servers
     * @param string $user
     * @param string $pass
     * @param string $bucket
     * @param int    $timeout
     * @param bool   $tcpKeepalive
     * @param bool   $dnssrv
     */
    public function __construct($servers, $user, $pass, $bucket, $timeout, $tcpKeepalive = true, $dnssrv = false)
    {
        $this->servers       = $servers;
        $this->user          = $user;
        $this->pass          = $pass;
        $this->bucket        = $bucket;
        $this->timeout       = $timeout;
        $this->tcpKeepalive  = $tcpKeepalive;
        $this->dnssrv        = $dnssrv;
    }


    public function delete($key)
    {
        $client = $this->clientFactory();
        if (!$client instanceof \CouchbaseBucket) {
            return false;
        }

        try {
            $metaDoc = $client->remove($key);
        } catch (\CouchbaseException $exception) {
            $metaDoc = false;
        }
        return $metaDoc instanceof \CouchbaseMetaDoc
            ? $metaDoc->cas
            : false;
    }

    public function get($key)
    {
        $client = $this->clientFactory();
        if (!$client instanceof \CouchbaseBucket) {
            return false;
        }

        try {
            $metaDoc = $client->get($key);
        } catch (\CouchbaseException $exception) {
            $metaDoc = false;
        }
        $value = false;
        if ($metaDoc instanceof \CouchbaseMetaDoc) {
            //Drasko: "In case the passed string is not unserializeable, FALSE is returned and E_NOTICE is issued."
            $unserializedValue = @unserialize($metaDoc->value);
            $value = is_string($metaDoc->value) && $unserializedValue !== false
                ? $unserializedValue
                : $metaDoc->value;
        }
        return $value;
    }

    public function replace($key, $value, $expiration)
    {
        $client = $this->clientFactory();
        if (!$client instanceof \CouchbaseBucket) {
            return false;
        }

        try {
            $metaDoc = $client->replace($key, serialize($value), ['expiry' => $expiration]);
        } catch (\CouchbaseException $exception) {
            $metaDoc = false;
        }
        return $metaDoc instanceof \CouchbaseMetaDoc
            ? $metaDoc->cas
            : false;
    }

    public function set($key, $value, $expiration)
    {
        $client = $this->clientFactory();
        if (!$client instanceof \CouchbaseBucket) {
            return false;
        }

        try {
            $metaDoc = $client->upsert($key, serialize($value), ['expiry' => $expiration]);
        } catch (\CouchbaseException $exception) {
            $metaDoc = false;
        }
        return $metaDoc instanceof \CouchbaseMetaDoc
            ? $metaDoc->cas
            : false;
    }

    public function clientFactory()
    {
        if ($this->clientBucket instanceof \CouchbaseBucket) {
            return $this->clientBucket;
        }
        $this->connect();
        return $this->clientBucket;
    }

    /**
     * @return void
     */
    private function connect()
    {
        $connectionString = sprintf(
            'couchbase://%s?operation_timeout=%f&dnssrv=%s&tcp_keepalive=%s',
            implode(',', array_map(function ($server) {
                return preg_replace('/:\d+$/', '', $server);
            }, $this->servers)),
            $this->timeout / 1000000,
            $this->dnssrv ? 'on' : 'off',
            $this->tcpKeepalive ? 'true' : 'false'
        );

        try {
            $this->clientCluster = new \CouchbaseCluster($connectionString);

            if ($this->user && $this->pass) {
                $this->clientCluster->authenticateAs($this->user, $this->pass);
            }

            $this->clientBucket = $this->clientCluster->openBucket($this->bucket);
        } catch (\Exception $e) {
            $this->clientCluster = null;
            $this->clientBucket = null;
        }
    }
}
