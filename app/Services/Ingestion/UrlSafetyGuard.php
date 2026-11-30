<?php

namespace App\Services\Ingestion;

class UrlSafetyGuard
{
    public function isSafeExternalUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }

        if (config('builder.web_search.allow_private_ips', false)) {
            return true;
        }

        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        // Direct IP check
        $trimmedHost = trim($host, '[]');
        if (filter_var($trimmedHost, FILTER_VALIDATE_IP) !== false) {
            return $this->isPublicIp($trimmedHost);
        }

        // Resolve DNS A/AAAA records where available
        $ips = @gethostbynamel($host);
        if (is_array($ips) && $ips !== []) {
            foreach ($ips as $ip) {
                if (! $this->isPublicIp($ip)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
