<?php

namespace App\Hr\Integrations;

/**
 * Looks up the addresses a host name points to (IPv4 and IPv6), for the webhook address check (WebhookUrls). Kept
 * apart so tests can answer without the network.
 */
class HostResolver
{
    /** @return list<string> Every address found; empty when the name does not resolve. */
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $addresses = [];

        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = @dns_get_record($host, $type);

            foreach (is_array($records) ? $records : [] as $record) {
                if (isset($record[$field]) && is_string($record[$field])) {
                    $addresses[] = $record[$field];
                }
            }
        }

        if ($addresses === []) {
            $addresses = @gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($addresses));
    }
}
