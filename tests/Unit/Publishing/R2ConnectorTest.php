<?php

namespace Tests\Unit\Publishing;

use App\Publishing\Cloudflare\R2Connector;
use App\Publishing\Cloudflare\S3R2Bucket;
use Aws\S3\S3Client;
use ReflectionProperty;
use Tests\TestCase;

/**
 * The integration suite points R2 calls at an S3-compatible server through SBBLOG_R2_ENDPOINT. That switch must
 * never work in production, where the endpoint always comes from the account ID.
 */
class R2ConnectorTest extends TestCase
{
    private const CONFIG = ['account_id' => '0123456789abcdef0123456789abcdef', 'bucket' => 'events', 'access_key_id' => 'a', 'secret_access_key' => 'b'];

    private function endpoint(): string
    {
        $bucket = (new R2Connector)->bucket(self::CONFIG);
        $this->assertInstanceOf(S3R2Bucket::class, $bucket);

        /** @var S3Client $client */
        $client = (new ReflectionProperty(S3R2Bucket::class, 'client'))->getValue($bucket);

        return (string) $client->getEndpoint();
    }

    public function test_the_endpoint_is_derived_from_the_account(): void
    {
        config(['sbblog.publishing.r2_endpoint' => null]);

        $this->assertSame('https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com', $this->endpoint());
    }

    public function test_the_test_endpoint_is_used_outside_production(): void
    {
        config(['sbblog.publishing.r2_endpoint' => 'http://s3:8333']);

        $this->assertSame('http://s3:8333', $this->endpoint());
    }

    public function test_the_test_endpoint_is_ignored_in_production(): void
    {
        config(['sbblog.publishing.r2_endpoint' => 'http://s3:8333']);
        $this->app['env'] = 'production';

        $this->assertSame('https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com', $this->endpoint());
    }
}
