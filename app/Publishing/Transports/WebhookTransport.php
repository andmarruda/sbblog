<?php

namespace App\Publishing\Transports;

use App\Models\EventTransport;
use App\Support\SafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * POSTs `{"events": [...]}` as JSON. `X-SBBlog-Signature: sha256=<hex>` is the HMAC of the raw body
 * with the transport secret; receivers should verify it and answer 2xx.
 */
class WebhookTransport implements Transport
{
    public function send(EventTransport $transport, array $envelopes): ?int
    {
        $url = (string) ($transport->config['url'] ?? '');

        if (! SafeUrl::isPublic($url)) {
            throw new TransportFailed('The webhook URL does not resolve to a public address.');
        }

        $body = (string) json_encode(['events' => $envelopes], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'SBBlog-Webhook/2',
                    'X-SBBlog-Blog' => $transport->blog_id,
                    'X-SBBlog-Signature' => 'sha256='.hash_hmac('sha256', $body, (string) ($transport->config['secret'] ?? '')),
                ])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (ConnectionException $exception) {
            throw new TransportFailed($exception->getMessage());
        }

        if (! $response->successful()) {
            throw new TransportFailed("Webhook answered HTTP {$response->status()}.", $response->status());
        }

        return $response->status();
    }

    /**
     * With a health URL, it must answer 2xx. Without one, any HTTP answer from the webhook URL
     * counts: the server is up, even if it only accepts POST.
     */
    public function probe(EventTransport $transport): bool
    {
        $health = (string) ($transport->config['health_url'] ?? '');
        $url = $health !== '' ? $health : (string) ($transport->config['url'] ?? '');

        if (! SafeUrl::isPublic($url)) {
            return false;
        }

        try {
            $request = Http::timeout(5)->withoutRedirecting()->withHeaders(['User-Agent' => 'SBBlog-Webhook/2']);

            return $health !== '' ? $request->get($url)->successful() : $request->head($url)->status() > 0;
        } catch (ConnectionException) {
            return false;
        }
    }
}
