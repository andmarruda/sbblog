<?php

namespace App\Actions\Blogs;

use App\Enums\DeliveryMode;
use App\Enums\TransportDriver;
use App\Enums\TransportStatus;
use App\Jobs\BuildSnapshot;
use App\Jobs\DispatchEvents;
use App\Models\Blog;
use App\Models\EventTransport;
use App\Models\User;
use App\Publishing\DeliverySetup;
use App\Support\AuditLogger;
use App\Support\SafeUrl;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How a blog's frontend receives its events: Cloudflare, Kafka or pull only (ADR 0002). Chosen
 * when the blog is created and changeable from Publishing. Credentials are tested before they
 * are stored.
 */
class ConfigureDelivery
{
    /** Fields that hold secrets: never sent back to the browser; left blank to keep them. */
    public const SECRETS = ['secret_access_key', 'password'];

    /** @var array<string, list<string>> */
    private const FIELDS = [
        'cloudflare' => ['account_id', 'bucket', 'jurisdiction', 'access_key_id', 'secret_access_key'],
        'kafka' => ['bootstrap_servers', 'security_protocol', 'sasl_mechanism', 'username', 'password', 'topic', 'consumer_group'],
    ];

    /**
     * What makes two configs the same destination: same place, so the position is kept.
     *
     * @var array<string, list<string>>
     */
    private const IDENTITY = [
        'cloudflare' => ['account_id', 'jurisdiction', 'bucket'],
        'kafka' => ['bootstrap_servers', 'topic'],
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Validation rules for a `delivery` object in a request.
     *
     * @param  bool  $secretsOptional  When the blog already has this destination, a blank secret keeps the stored one.
     * @return array<string, array<int, mixed>>
     */
    public static function rules(bool $secretsOptional = false): array
    {
        $cloudflare = 'required_if:delivery.mode,cloudflare';
        $kafka = 'required_if:delivery.mode,kafka';
        $secret = fn (string $mode) => $secretsOptional ? 'nullable' : "required_if:delivery.mode,{$mode}";
        $protocols = app()->isProduction() ? ['SASL_SSL'] : ['SASL_SSL', 'SASL_PLAINTEXT', 'PLAINTEXT'];
        $saslNeeded = 'required_unless:delivery.security_protocol,PLAINTEXT';

        return [
            'delivery' => ['required', 'array'],
            'delivery.mode' => ['required', Rule::enum(DeliveryMode::class)],

            'delivery.account_id' => ['nullable', $cloudflare, 'string', 'regex:/^[a-f0-9]{32}$/'],
            'delivery.bucket' => ['nullable', $cloudflare, 'string', 'regex:/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/'],
            'delivery.jurisdiction' => ['nullable', 'string', Rule::in(['none', 'eu', 'fedramp'])],
            'delivery.access_key_id' => ['nullable', $cloudflare, 'string', 'max:128'],
            'delivery.secret_access_key' => ['nullable', $secret('cloudflare'), 'string', 'max:256'],

            'delivery.bootstrap_servers' => ['nullable', $kafka, 'string', 'max:1000', self::publicBrokers(...)],
            'delivery.security_protocol' => ['nullable', $kafka, 'string', Rule::in($protocols)],
            'delivery.sasl_mechanism' => ['nullable', 'exclude_unless:delivery.mode,kafka', $saslNeeded, 'string', Rule::in(['SCRAM-SHA-512', 'SCRAM-SHA-256', 'PLAIN'])],
            'delivery.username' => ['nullable', 'exclude_unless:delivery.mode,kafka', $saslNeeded, 'string', 'max:255'],
            'delivery.password' => ['nullable', 'exclude_unless:delivery.mode,kafka', ...($secretsOptional ? [] : [$saslNeeded]), 'string', 'max:1000'],
            'delivery.topic' => ['nullable', $kafka, 'string', 'regex:/^[a-zA-Z0-9._-]{1,249}$/'],
            'delivery.consumer_group' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9._-]{1,249}$/'],
        ];
    }

    /**
     * Builds the config from validated input, keeps stored secrets left blank, and checks the
     * destination answers.
     *
     * @param  array<string, mixed>  $input  The validated `delivery` object.
     *
     * @throws ValidationException
     */
    public function prepare(array $input, ?Blog $blog = null): DeliverySetup
    {
        $mode = DeliveryMode::from((string) $input['mode']);
        $driver = $mode->driver();

        if ($driver === null) {
            return DeliverySetup::pull();
        }

        $config = [];

        foreach (self::FIELDS[$mode->value] ?? [] as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            // "none" is the form's choice for "no jurisdiction".
            $config[$field] = $value === '' || ($field === 'jurisdiction' && $value === 'none') ? null : $value;
        }

        $current = $blog === null ? null : self::primary($blog);

        foreach (self::SECRETS as $field) {
            if (array_key_exists($field, $config) && $config[$field] === null && $current?->driver === $driver) {
                $config[$field] = $current->config[$field] ?? null;
            }
        }

        if ($driver === TransportDriver::Cloudflare && ($config['secret_access_key'] ?? null) === null) {
            throw ValidationException::withMessages(['delivery.secret_access_key' => __('Enter the secret access key.')]);
        }

        if ($driver === TransportDriver::Kafka && ($config['security_protocol'] ?? null) !== 'PLAINTEXT' && ($config['password'] ?? null) === null) {
            throw ValidationException::withMessages(['delivery.password' => __('Enter the password.')]);
        }

        $probe = new EventTransport(['blog_id' => $blog->id ?? '', 'driver' => $driver, 'config' => $config]);

        if (! DispatchEvents::driver($driver)->probe($probe)) {
            $field = $driver === TransportDriver::Cloudflare ? 'delivery.bucket' : 'delivery.bootstrap_servers';

            throw ValidationException::withMessages([$field => $driver === TransportDriver::Cloudflare
                ? __('Could not reach this R2 bucket with these credentials.')
                : __('Could not reach this Kafka topic with these settings.')]);
        }

        return new DeliverySetup($mode, $config);
    }

    /**
     * Stores the choice. The same destination keeps its position; a new one starts after the
     * blog's latest event, and a Cloudflare bucket gets a snapshot to bootstrap from.
     */
    public function apply(Blog $blog, DeliverySetup $setup, ?User $actor = null): void
    {
        DB::transaction(function () use ($blog, $setup, $actor) {
            $driver = $setup->mode->driver();
            $current = self::primary($blog);
            $same = $current !== null && $current->driver === $driver
                && self::identity($driver, $current->config ?? []) === self::identity($driver, $setup->config);

            if ($same) {
                $current->update([
                    'config' => $setup->config,
                    'enabled' => true,
                    'status' => TransportStatus::Active,
                    'failed_attempts' => 0,
                    'next_attempt_at' => null,
                    'suspended_at' => null,
                ]);
            } else {
                $current?->delete();

                if ($driver !== null) {
                    $blog->eventTransports()->create([
                        'driver' => $driver,
                        'config' => $setup->config,
                        'enabled' => true,
                        'last_dispatched_sequence' => (int) $blog->event_sequence,
                    ]);

                    if ($driver === TransportDriver::Cloudflare) {
                        BuildSnapshot::dispatch($blog)->afterCommit();
                    }
                }
            }

            $blog->update(['delivery_mode' => $setup->mode]);
            $this->audit->record('blog.delivery_configured', $blog, ['mode' => $setup->mode->value, 'new_destination' => ! $same], blog: $blog, actor: $actor);
        });
    }

    public static function primary(Blog $blog): ?EventTransport
    {
        return $blog->eventTransports()->whereIn('driver', [TransportDriver::Cloudflare, TransportDriver::Kafka])->first();
    }

    /**
     * The primary transport's settings without secrets, to prefill the form.
     *
     * @return array<string, string|null>
     */
    public static function safeConfig(?EventTransport $transport): array
    {
        if ($transport === null) {
            return [];
        }

        return array_diff_key($transport->config ?? [], array_flip(self::SECRETS));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<mixed>
     */
    private static function identity(?TransportDriver $driver, array $config): array
    {
        return $driver === null ? [] : array_map(fn (string $field) => $config[$field] ?? null, self::IDENTITY[$driver->value] ?? []);
    }

    /**
     * Each `host:port` must resolve to a public address (SSRF), like webhook URLs.
     */
    private static function publicBrokers(string $attribute, mixed $value, Closure $fail): void
    {
        foreach (array_filter(array_map('trim', explode(',', (string) $value))) as $broker) {
            if (! preg_match('/^[a-zA-Z0-9.-]+:\d{2,5}$/', $broker) || ! SafeUrl::isPublic("tcp://{$broker}")) {
                $fail(__('Each broker must be a public host:port.'));

                return;
            }
        }
    }
}
