<?php

namespace App\Hr\Links;

use App\Demo\HrmsDemo;
use App\Models\HrLink;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Calls another install. The address is checked before every call (LinkUrls) and the connection goes to the address
 * that was checked, never following a redirect, with short time limits. A call on a link is signed (LinkSigner). An
 * answer that is not a 2xx JSON object fails, with only its status and a short, cleaned excerpt of its message kept.
 * Nothing is ever sent from the HRMS demo.
 */
class LinkClient
{
    public const PATH = '/api/hr/link/v1/';

    public const TIMEOUT_SECONDS = 20;

    /** The largest answer read, in bytes. */
    public const MAX_ANSWER = 262144;

    public function __construct(private readonly LinkUrls $urls) {}

    /**
     * A signed call on a link.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> The answer's JSON object.
     *
     * @throws LinkCallFailed
     */
    public function call(HrLink $link, string $endpoint, array $data): array
    {
        $body = self::encode($data);
        $receiver = $link->isSubsidiary() ? HrLink::HEAD_OFFICE : HrLink::SUBSIDIARY;
        $headers = LinkSigner::headers($link->secret, $link->link_key, $receiver, 'POST', self::PATH.$endpoint, $body, now()->getTimestamp());

        return $this->post($link->remote_url, $endpoint, $body, $headers);
    }

    /**
     * The pairing call a subsidiary makes with an invitation. It carries the invitation's one-time token in its body.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws LinkCallFailed
     */
    public function pair(string $baseUrl, array $data): array
    {
        return $this->post($baseUrl, 'pair', self::encode($data), []);
    }

    /** @param  array<string, mixed>  $data */
    public static function encode(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function post(string $baseUrl, string $endpoint, string $body, array $headers): array
    {
        if (HrmsDemo::active()) {
            throw new LinkCallFailed('Nothing is sent to other installs from the demo.');
        }

        try {
            $target = $this->urls->check($baseUrl);
        } catch (InvalidArgumentException $refused) {
            throw new LinkCallFailed($refused->getMessage());
        }

        $options = ['allow_redirects' => false];

        if ($target['ip'] !== null) {
            $options['curl'] = [CURLOPT_RESOLVE => [$target['host'].':'.$target['port'].':'.(str_contains($target['ip'], ':') ? '['.$target['ip'].']' : $target['ip'])]];
        }

        try {
            $response = Http::withOptions($options)
                ->connectTimeout(5)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withHeaders(['User-Agent' => 'HR-Link/1', 'Accept' => 'application/json'] + $headers)
                ->withBody($body, 'application/json')
                ->post(LinkUrls::normalise($baseUrl).self::PATH.$endpoint);
        } catch (Throwable $exception) {
            throw new LinkCallFailed('Could not reach '.$target['host'].': '.class_basename($exception).'.');
        }

        $raw = substr($response->body(), 0, self::MAX_ANSWER + 1);
        $answer = strlen($raw) > self::MAX_ANSWER ? null : json_decode($raw, true, 16);

        if (! $response->successful()) {
            $message = is_array($answer) && is_string($answer['error']['message'] ?? null) ? self::clean($answer['error']['message']) : '';

            throw new LinkCallFailed('The other install answered '.$response->status().($message !== '' ? ': '.$message : '.'), $response->status());
        }

        if (! is_array($answer) || array_is_list($answer) && $answer !== []) {
            throw new LinkCallFailed('The other install\'s answer could not be read.');
        }

        return $answer;
    }

    /** At most 200 printable characters of text from the other install. */
    public static function clean(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/[^\P{C}]+/u', ' ', mb_substr($text, 0, 400))), 0, 200);
    }
}
