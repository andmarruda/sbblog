<?php

namespace Tests\Integration;

use App\Actions\Content\ArticleEditor;
use App\Models\Article;
use App\Models\Blog;
use App\Models\Language;
use App\Models\User;
use App\Models\Workspace;
use App\Publishing\SchemaValidator;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RuntimeException;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;
use Throwable;

/**
 * Base for the real-world suite: no fakes, every transport talks to a real service from
 * docker/ci/compose.yml. Tests are skipped unless SBBLOG_INTEGRATION=1, so running this
 * directory by accident outside Docker does nothing.
 */
abstract class IntegrationTestCase extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private static bool $bucketReady = false;

    protected function setUp(): void
    {
        if (getenv('SBBLOG_INTEGRATION') !== '1') {
            $this->markTestSkipped('Real-world integration suite: run it with docker/ci/compose.yml.');
        }

        parent::setUp();

        $this->seedReferenceData();
        $this->ensureBucket();
    }

    /**
     * The S3 server starts empty; create the bucket once per run. Its S3 gateway can come up a
     * moment after the healthcheck passes, so retry for a while.
     */
    private function ensureBucket(): void
    {
        if (self::$bucketReady) {
            return;
        }

        $bucket = self::env('IT_R2_BUCKET');
        $deadline = microtime(true) + 60;

        while (true) {
            try {
                if (! $this->s3()->doesBucketExistV2($bucket)) {
                    $this->s3()->createBucket(['Bucket' => $bucket]);
                }

                self::$bucketReady = true;

                return;
            } catch (Throwable $exception) {
                if (microtime(true) > $deadline) {
                    throw $exception;
                }

                usleep(500_000);
            }
        }
    }

    protected static function env(string $name): string
    {
        $value = getenv($name);

        if ($value === false || $value === '') {
            throw new RuntimeException("Missing {$name}; run the suite through docker/ci/compose.yml.");
        }

        return $value;
    }

    // --- Console actions -------------------------------------------------------------------

    /**
     * Creates a blog through the console's own form, so validation and the real probe run.
     *
     * @param  array<string, string>  $delivery
     */
    protected function createBlog(Workspace $workspace, User $owner, array $delivery, string $name): TestResponse
    {
        return $this->actingAs($owner)->post("/{$workspace->slug}/settings/blogs", [
            'name' => $name,
            'language_id' => Language::query()->where('code', 'pt-BR')->value('id'),
            'delivery' => $delivery,
        ]);
    }

    protected function blog(string $slug): Blog
    {
        return Blog::query()->where('slug', $slug)->sole();
    }

    protected function publish(Blog $blog, int $count): void
    {
        foreach (range(1, $count) as $i) {
            app(ArticleEditor::class)->publish(Article::factory()->for($blog)->create());
        }
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    protected function assertValidEnvelope(array $envelope): void
    {
        $this->assertSame([], app(SchemaValidator::class)->errors(
            json_decode((string) json_encode($envelope)),
            'events/envelope.schema.json',
        ), 'Every delivered event must match the public envelope schema.');
    }

    // --- Kafka -----------------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    protected function kafkaPlaintext(string $topic = 'sbblog.it.events', array $overrides = []): array
    {
        return [
            'mode' => 'kafka', 'bootstrap_servers' => self::env('IT_KAFKA_PLAINTEXT'),
            'security_protocol' => 'PLAINTEXT', 'topic' => $topic, ...$overrides,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function kafkaSasl(array $overrides = []): array
    {
        return [
            'mode' => 'kafka', 'bootstrap_servers' => self::env('IT_KAFKA_SASL'),
            'security_protocol' => 'SASL_PLAINTEXT', 'sasl_mechanism' => 'PLAIN',
            'username' => self::env('IT_KAFKA_SASL_USER'), 'password' => self::env('IT_KAFKA_SASL_PASSWORD'),
            'topic' => 'sbblog.it.sasl', ...$overrides,
        ];
    }

    /**
     * Reads a topic from the beginning, the way a blog's frontend would, and returns the
     * messages keyed by this blog. Topics are shared between tests, so other blogs' messages
     * are skipped.
     *
     * @return list<array{key: string, value: array<string, mixed>, headers: array<string, string>, partition: int}>
     */
    protected function consumeKafka(string $topic, string $blogId, int $expected, ?string $group = null, bool $commit = false): array
    {
        $conf = new Conf;
        $conf->set('bootstrap.servers', self::env('IT_KAFKA_PLAINTEXT'));
        $conf->set('group.id', $group ?? 'it-reader-'.bin2hex(random_bytes(6)));
        $conf->set('auto.offset.reset', 'earliest');
        $conf->set('enable.auto.commit', 'false');
        $conf->set('enable.partition.eof', 'true');

        $consumer = new KafkaConsumer($conf);
        $consumer->subscribe([$topic]);

        $found = [];
        $deadline = microtime(true) + 45;
        $eof = [];

        while (microtime(true) < $deadline) {
            $message = $consumer->consume(1000);

            if ($message->err === RD_KAFKA_RESP_ERR__PARTITION_EOF) {
                $eof[$message->partition] = true;

                // Every partition read to the end and enough messages seen.
                if (count($found) >= $expected && count($eof) >= 3) {
                    break;
                }

                continue;
            }

            if ($message->err === RD_KAFKA_RESP_ERR__TIMED_OUT) {
                continue;
            }

            $this->assertSame(RD_KAFKA_RESP_ERR_NO_ERROR, $message->err, (string) $message->errstr());
            unset($eof[$message->partition]);

            if ($message->key === $blogId) {
                $found[] = [
                    'key' => (string) $message->key,
                    'value' => json_decode((string) $message->payload, true),
                    'headers' => array_map('strval', $message->headers ?? []),
                    'partition' => $message->partition,
                ];
            }
        }

        if ($commit) {
            $consumer->commit();
        }

        $consumer->close();

        return $found;
    }

    // --- R2 (SeaweedFS) ------------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    protected function cloudflare(array $overrides = []): array
    {
        return [
            'mode' => 'cloudflare',
            // Any 32-hex account passes validation; SBBLOG_R2_ENDPOINT points the client at SeaweedFS.
            'account_id' => '0123456789abcdef0123456789abcdef',
            'bucket' => self::env('IT_R2_BUCKET'), 'jurisdiction' => 'none',
            'access_key_id' => self::env('IT_R2_ACCESS_KEY'), 'secret_access_key' => self::env('IT_R2_SECRET_KEY'),
            ...$overrides,
        ];
    }

    protected function s3(): S3Client
    {
        return new S3Client([
            'version' => 'latest', 'region' => 'auto', 'use_path_style_endpoint' => true,
            'endpoint' => self::env('IT_R2_ENDPOINT'),
            'credentials' => ['key' => self::env('IT_R2_ACCESS_KEY'), 'secret' => self::env('IT_R2_SECRET_KEY')],
        ]);
    }

    protected function r2Object(string $key): ?string
    {
        try {
            // Raw bytes, as a Worker reads them: Guzzle would otherwise gunzip
            // Content-Encoding: gzip objects (the snapshots) on the way in.
            return (string) $this->s3()->getObject([
                'Bucket' => self::env('IT_R2_BUCKET'), 'Key' => $key, '@http' => ['decode_content' => false],
            ])['Body'];
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 404) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @return list<string>
     */
    protected function r2Keys(string $prefix): array
    {
        $result = $this->s3()->listObjectsV2(['Bucket' => self::env('IT_R2_BUCKET'), 'Prefix' => $prefix]);

        return array_values(array_map(fn (array $object) => (string) $object['Key'], $result['Contents'] ?? []));
    }

    // --- Webhook receiver ------------------------------------------------------------------

    protected function sinkUrl(string $path = '/hook'): string
    {
        return rtrim(self::env('IT_WEBHOOK_URL'), '/').$path;
    }

    protected function resetSink(int $status = 200): void
    {
        Http::delete($this->sinkUrl('/_requests'))->throw();
        Http::put($this->sinkUrl("/_status/{$status}"))->throw();
    }

    protected function sinkAnswers(int $status): void
    {
        Http::put($this->sinkUrl("/_status/{$status}"))->throw();
    }

    /**
     * @return list<array{headers: array<string, string>, body: string}>
     */
    protected function sinkRequests(): array
    {
        $response = Http::get($this->sinkUrl('/_requests'))->throw();
        $requests = $response->json();

        if (! is_array($requests)) {
            $this->fail('The webhook receiver answered something other than JSON: '.mb_substr($response->body(), 0, 2000));
        }

        return $requests;
    }
}
