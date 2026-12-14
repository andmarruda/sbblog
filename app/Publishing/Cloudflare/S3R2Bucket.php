<?php

namespace App\Publishing\Cloudflare;

use App\Publishing\Transports\TransportFailed;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Throwable;

class S3R2Bucket implements R2Bucket
{
    public function __construct(private readonly S3Client $client, private readonly string $bucket) {}

    public function exists(string $key): bool
    {
        try {
            $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);

            return true;
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 404) {
                return false;
            }

            throw self::failed($exception);
        }
    }

    public function put(string $key, string $body, string $contentType, ?string $contentEncoding = null): void
    {
        try {
            $this->client->putObject(array_filter([
                'Bucket' => $this->bucket,
                'Key' => $key,
                'Body' => $body,
                'ContentType' => $contentType,
                'ContentEncoding' => $contentEncoding,
            ], fn ($value) => $value !== null));
        } catch (Throwable $exception) {
            throw self::failed($exception);
        }
    }

    public function get(string $key): ?string
    {
        try {
            return (string) $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $key])['Body'];
        } catch (AwsException $exception) {
            if ($exception->getStatusCode() === 404) {
                return null;
            }

            throw self::failed($exception);
        }
    }

    public function reachable(): bool
    {
        try {
            $this->client->headBucket(['Bucket' => $this->bucket]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function failed(Throwable $exception): TransportFailed
    {
        $status = $exception instanceof AwsException ? $exception->getStatusCode() : null;
        $message = $exception instanceof AwsException
            ? 'R2 answered '.($status ?? 'no status').': '.($exception->getAwsErrorMessage() ?? $exception->getAwsErrorCode() ?? 'unknown error')
            : $exception->getMessage();

        return new TransportFailed($message, $status);
    }
}
