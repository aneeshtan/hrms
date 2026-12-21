<?php

namespace App\Jobs\Hr;

use App\Demo\HrmsDemo;
use App\Hr\Integrations\WebhookEvents;
use App\Hr\Integrations\WebhookSigner;
use App\Hr\Integrations\WebhookUrls;
use App\Models\HrWebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Sends one HR event to one endpoint (App\Hr\Integrations\WebhookEvents). The address is checked again before every
 * attempt and the connection goes to the address that was checked, never following a redirect. A 2xx answer is
 * delivered. Anything else is tried again later, up to MAX_ATTEMPTS in all with growing waits; then the delivery has
 * failed and its endpoint is marked failing until a later delivery succeeds. Only the status code and a short excerpt of
 * the answer are kept. The job never throws, so a delivery can never fail the HR action that caused it, even when the
 * queue runs jobs straight away. Nothing is sent inside the HRMS demo or to an endpoint that was switched off.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public const MAX_ATTEMPTS = 6;

    /** Seconds to wait after each failed attempt before the next. */
    public const BACKOFF = [60, 300, 900, 3600, 10800];

    public const TIMEOUT_SECONDS = 10;

    /** The queue counts a release as an attempt; the delivery row keeps the real count, so the queue's limit is wide. */
    public int $tries = 20;

    public int $timeout = 30;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue(WebhookEvents::QUEUE);
    }

    public function handle(WebhookUrls $urls): void
    {
        try {
            $this->attempt($urls);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function attempt(WebhookUrls $urls): void
    {
        $delivery = HrWebhookDelivery::query()->with('endpoint')->find($this->deliveryId);
        $endpoint = $delivery?->endpoint;

        if ($delivery === null || $endpoint === null || $delivery->status !== HrWebhookDelivery::PENDING || HrmsDemo::active()) {
            return;
        }

        if (! $endpoint->is_active) {
            $this->fail($delivery, null, 'The endpoint was switched off.', final: true);

            return;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $delivery->forceFill(['attempts' => $delivery->attempts + 1])->save();

        try {
            $target = $urls->check($endpoint->url);
        } catch (InvalidArgumentException $refused) {
            $this->fail($delivery, null, $refused->getMessage());

            return;
        }

        $timestamp = now()->getTimestamp();

        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'curl' => [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.(str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'])]],
            ])
                ->connectTimeout(5)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    'User-Agent' => 'HR-Webhooks/1',
                    'X-HR-Event' => $delivery->event,
                    'X-HR-Delivery' => $delivery->event_id,
                    WebhookSigner::HEADER => WebhookSigner::header($endpoint->secret, $timestamp, $body),
                ])
                ->withBody($body, 'application/json')
                ->post($endpoint->url);
        } catch (Throwable $exception) {
            $this->fail($delivery, null, 'Could not connect: '.class_basename($exception));

            return;
        }

        $excerpt = self::excerpt($response->body());

        if ($response->successful()) {
            $delivery->forceFill([
                'status' => HrWebhookDelivery::DELIVERED,
                'response_code' => $response->status(),
                'response_excerpt' => $excerpt,
                'last_error' => null,
                'next_attempt_at' => null,
                'delivered_at' => now(),
            ])->save();
            $endpoint->forceFill(['consecutive_failures' => 0, 'failing_since' => null, 'last_success_at' => now()])->save();

            return;
        }

        $this->fail($delivery, $response->status(), 'The endpoint answered '.$response->status().'.', excerpt: $excerpt);
    }

    /** Records a failed attempt, and either waits for the next or gives up and marks the endpoint failing. */
    private function fail(HrWebhookDelivery $delivery, ?int $code, string $error, bool $final = false, ?string $excerpt = null): void
    {
        $final = $final || $delivery->attempts >= self::MAX_ATTEMPTS;
        $wait = self::BACKOFF[max(0, $delivery->attempts - 1)] ?? self::BACKOFF[count(self::BACKOFF) - 1];

        $delivery->forceFill([
            'status' => $final ? HrWebhookDelivery::FAILED : HrWebhookDelivery::PENDING,
            'response_code' => $code,
            'response_excerpt' => $excerpt,
            'last_error' => mb_substr($error, 0, 300),
            'next_attempt_at' => $final ? null : now()->addSeconds($wait),
        ])->save();

        if ($final) {
            $endpoint = $delivery->endpoint;
            $endpoint?->forceFill([
                'consecutive_failures' => $endpoint->consecutive_failures + 1,
                'failing_since' => $endpoint->failing_since ?? now(),
            ])->save();

            return;
        }

        $this->release($wait);
    }

    /** The first 200 printable characters of an answer. */
    private static function excerpt(string $body): ?string
    {
        $clean = trim((string) preg_replace('/[^\P{C}\n]+/u', ' ', mb_substr($body, 0, 400)));

        return $clean === '' ? null : mb_substr($clean, 0, 200);
    }
}
