<?php

namespace App\Publishing\Cloudflare;

use Aws\S3\S3Client;

/**
 * Builds an R2 bucket client from a transport's config. The endpoint is derived from the
 * account ID, never taken from the user, so the console can't be pointed at other hosts.
 */
class R2Connector
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function bucket(array $config): R2Bucket
    {
        $jurisdiction = (string) ($config['jurisdiction'] ?? '');
        $host = ((string) ($config['account_id'] ?? '')).($jurisdiction !== '' ? ".{$jurisdiction}" : '').'.r2.cloudflarestorage.com';

        $client = new S3Client([
            'version' => 'latest',
            'region' => 'auto',
            'endpoint' => self::testEndpoint() ?? "https://{$host}",
            'use_path_style_endpoint' => true,
            'credentials' => [
                'key' => (string) ($config['access_key_id'] ?? ''),
                'secret' => (string) ($config['secret_access_key'] ?? ''),
            ],
            'http' => ['connect_timeout' => 5, 'timeout' => 15],
        ]);

        return new S3R2Bucket($client, (string) ($config['bucket'] ?? ''));
    }

    /**
     * The integration suite's S3-compatible server. It comes from the environment, never from
     * the user, and production always talks to R2.
     */
    private static function testEndpoint(): ?string
    {
        $endpoint = config('sbblog.publishing.r2_endpoint');

        return is_string($endpoint) && $endpoint !== '' && ! app()->isProduction() ? $endpoint : null;
    }
}
