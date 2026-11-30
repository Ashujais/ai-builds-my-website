<?php

namespace App\Services\Ingestion;

use App\Services\Security\PromptInjectionGuard;
use Illuminate\Support\Facades\Http;

class WebScraperService
{
    public function __construct(
        private readonly UrlSafetyGuard $urlSafetyGuard,
        private readonly PromptInjectionGuard $injectionGuard,
    ) {}

    /**
     * Fetch and safely parse a submitted website, Google Business listing, or social link.
     *
     * @return array{
     *     source_type: string,
     *     platform: string,
     *     label: string,
     *     fetch_status: string,
     *     status_message: string,
     *     raw_excerpt: string,
     *     extracted_facts: array<int, array{key: string, value: string, quote: ?string, structured?: array<string, mixed>, confidence: float}>,
     *     url_metadata: array<string, mixed>,
     *     security_flags: array<int, array<string, mixed>>
     * }
     */
    public function fetchUrl(string $url, ?string $explicitType = null): array
    {
        $cleanUrl = $this->injectionGuard->sanitizeSafeUrl($url);
        if ($cleanUrl === null || ! $this->urlSafetyGuard->isSafeExternalUrl($cleanUrl)) {
            return [
                'source_type' => $explicitType ?: 'website_link',
                'platform' => 'invalid',
                'label' => mb_substr($url, 0, 120),
                'fetch_status' => 'unreachable',
                'status_message' => 'URL was rejected because it is malformed or targets a restricted internal network.',
                'raw_excerpt' => '',
                'extracted_facts' => [],
                'url_metadata' => [],
                'security_flags' => [],
            ];
        }

        $platform = $this->detectPlatform($cleanUrl, $explicitType);
        $sourceType = $explicitType ?: $this->mapPlatformToSourceType($platform);
        $urlMetadata = $this->extractMetadataFromUrl($cleanUrl, $platform);
        $host = parse_url($cleanUrl, PHP_URL_HOST) ?: $cleanUrl;
        $label = $urlMetadata['label'] ?? $host;

        $baseFacts = [];
        if ($platform !== 'website' && $platform !== 'google_business') {
            $baseFacts[] = [
                'key' => 'social_link',
                'value' => $cleanUrl,
                'quote' => $cleanUrl,
                'structured' => [
                    'platform' => $platform,
                    'url' => $cleanUrl,
                    'handle' => $urlMetadata['handle'] ?? null,
                ],
                'confidence' => 1.0,
            ];
        } elseif ($platform === 'google_business') {
            $baseFacts[] = [
                'key' => 'google_business_url',
                'value' => $cleanUrl,
                'quote' => $cleanUrl,
                'structured' => ['url' => $cleanUrl, 'place_name' => $urlMetadata['place_name'] ?? null],
                'confidence' => 1.0,
            ];
            if (! empty($urlMetadata['place_name'])) {
                $baseFacts[] = [
                    'key' => 'business_name',
                    'value' => $urlMetadata['place_name'],
                    'quote' => 'Extracted from Google Maps URL path',
                    'confidence' => 0.72,
                ];
            }
        } else {
            $baseFacts[] = [
                'key' => 'website',
                'value' => $cleanUrl,
                'quote' => $cleanUrl,
                'confidence' => 1.0,
            ];
        }

        try {
            $response = Http::timeout((int) config('builder.web_search.timeout', 10))
                ->withHeaders([
                    'User-Agent' => (string) config('builder.web_search.user_agent'),
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language' => 'en-US,en;q=0.9',
                ])
                ->withOptions([
                    'allow_redirects' => ['max' => 5, 'track_redirects' => true],
                ])
                ->get($cleanUrl);
        } catch (\Throwable $e) {
            return [
                'source_type' => $sourceType,
                'platform' => $platform,
                'label' => $label,
                'fetch_status' => 'unreachable',
                'status_message' => "Could not connect to {$host} ({$e->getMessage()}). Preserved the link for your website.",
                'raw_excerpt' => '',
                'extracted_facts' => $baseFacts,
                'url_metadata' => $urlMetadata,
                'security_flags' => [],
            ];
        }

        $statusCode = $response->status();
        $body = $response->body();
        $effectiveUrl = $cleanUrl;
        $redirectHistory = $response->handlerStats()['redirect_url'] ?? null;
        if (is_string($redirectHistory) && $redirectHistory !== '') {
            $effectiveUrl = $redirectHistory;
        }

        // Check if site blocked scraping, returned login wall, captcha, or rate limit
        $blockReason = $this->detectScrapingBlock($statusCode, $body, $effectiveUrl, $platform);
        if ($blockReason !== null) {
            return [
                'source_type' => $sourceType,
                'platform' => $platform,
                'label' => $label,
                'fetch_status' => $blockReason['status'],
                'status_message' => $blockReason['message'],
                'raw_excerpt' => '',
                'extracted_facts' => $baseFacts,
                'url_metadata' => $urlMetadata,
                'security_flags' => [],
            ];
        }

        if ($statusCode >= 400) {
            return [
                'source_type' => $sourceType,
                'platform' => $platform,
                'label' => $label,
                'fetch_status' => 'unreachable',
                'status_message' => "Site returned HTTP {$statusCode}. Kept the URL link only without inventing page content.",
                'raw_excerpt' => '',
                'extracted_facts' => $baseFacts,
                'url_metadata' => $urlMetadata,
                'security_flags' => [],
            ];
        }

        $parsed = $this->injectionGuard->sanitizeHtmlAndExtractVisibleText($body, $label);
        $extractedFacts = $baseFacts;

        // Parse JSON-LD structured data if present
        foreach ($parsed['json_ld'] as $ldBlock) {
            $extractedFacts = array_merge($extractedFacts, $this->extractFactsFromJsonLd($ldBlock));
        }

        // Parse OpenGraph / Meta tags
        $ogTitle = $parsed['meta']['og:title'] ?? $parsed['title'] ?? null;
        $ogDesc = $parsed['meta']['og:description'] ?? $parsed['meta']['description'] ?? null;

        if (is_string($ogDesc) && mb_strlen($ogDesc) >= 20 && ! $this->looksLikeGenericPlatformBoilerplate($ogDesc)) {
            $extractedFacts[] = [
                'key' => 'description',
                'value' => $ogDesc,
                'quote' => $ogDesc,
                'confidence' => 0.85,
            ];
        }

        if (is_string($ogTitle) && $ogTitle !== '' && $platform === 'website') {
            $cleanTitle = trim((string) preg_split('/\s+[|\-–—•]\s+/', $ogTitle)[0]);
            if ($cleanTitle !== '' && mb_strlen($cleanTitle) <= 80 && ! $this->looksLikeGenericPlatformBoilerplate($cleanTitle)) {
                $extractedFacts[] = [
                    'key' => 'business_name',
                    'value' => $cleanTitle,
                    'quote' => $ogTitle,
                    'confidence' => 0.78,
                ];
            }
        }

        // Extract explicit contact info from visible text
        $textExcerpt = mb_substr($parsed['text'], 0, 18000);
        if ($textExcerpt === '' && $ogDesc === null && $parsed['json_ld'] === []) {
            return [
                'source_type' => $sourceType,
                'platform' => $platform,
                'label' => $label,
                'fetch_status' => 'partial_url_only',
                'status_message' => "{$label} requires client-side JavaScript or hid public text. Preserved your link; upload screenshots/PDF or paste bio if needed.",
                'raw_excerpt' => '',
                'extracted_facts' => $baseFacts,
                'url_metadata' => $urlMetadata,
                'security_flags' => $parsed['flags'],
            ];
        }

        return [
            'source_type' => $sourceType,
            'platform' => $platform,
            'label' => $label,
            'fetch_status' => 'extracted',
            'status_message' => 'Fetched and verified page content.',
            'raw_excerpt' => trim(implode("\n\n", array_filter([
                $ogTitle ? "Page Title: {$ogTitle}" : null,
                $ogDesc ? "Meta Description: {$ogDesc}" : null,
                $textExcerpt,
            ]))),
            'extracted_facts' => $extractedFacts,
            'url_metadata' => array_merge($urlMetadata, [
                'page_title' => $ogTitle,
                'meta_description' => $ogDesc,
                'has_json_ld' => $parsed['json_ld'] !== [],
            ]),
            'security_flags' => $parsed['flags'],
        ];
    }

    public function detectPlatform(string $url, ?string $explicitType = null): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        if ($explicitType === 'google_business' || str_contains($host, 'g.page') || str_contains($host, 'maps.app.goo.gl') || (str_contains($host, 'google.') && str_contains($path, '/maps'))) {
            return 'google_business';
        }
        if (str_contains($host, 'instagram.com')) {
            return 'instagram';
        }
        if (str_contains($host, 'facebook.com') || str_contains($host, 'fb.com')) {
            return 'facebook';
        }
        if (str_contains($host, 'linkedin.com')) {
            return 'linkedin';
        }
        if (str_contains($host, 'twitter.com') || str_contains($host, 'x.com')) {
            return 'x_twitter';
        }
        if (str_contains($host, 'tiktok.com')) {
            return 'tiktok';
        }
        if (str_contains($host, 'youtube.com') || str_contains($host, 'youtu.be')) {
            return 'youtube';
        }
        if (str_contains($host, 'yelp.com')) {
            return 'yelp';
        }

        return 'website';
    }

    private function mapPlatformToSourceType(string $platform): string
    {
        return match ($platform) {
            'google_business' => 'google_business',
            'website' => 'website_link',
            default => 'social_link',
        };
    }

    /**
     * @return array<string, string>
     */
    private function extractMetadataFromUrl(string $url, string $platform): array
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $segments = $path === '' ? [] : explode('/', $path);

        if ($platform === 'google_business') {
            $placeName = null;
            $placeIdx = array_search('place', $segments, true);
            if ($placeIdx !== false && isset($segments[$placeIdx + 1])) {
                $placeName = urldecode(str_replace('+', ' ', $segments[$placeIdx + 1]));
            }

            return array_filter([
                'label' => $placeName ? "Google Business: {$placeName}" : 'Google Business Listing',
                'place_name' => $placeName,
            ]);
        }

        if (in_array($platform, ['instagram', 'facebook', 'x_twitter', 'tiktok', 'youtube'], true) && isset($segments[0])) {
            $handle = ltrim($segments[0], '@');
            if (! in_array(strtolower($handle), ['p', 'reel', 'share', 'watch', 'pages', 'profile.php'], true)) {
                return [
                    'label' => ucfirst($platform)." (@{$handle})",
                    'handle' => "@{$handle}",
                ];
            }
        }

        if ($platform === 'linkedin' && count($segments) >= 2) {
            return [
                'label' => 'LinkedIn ('.$segments[1].')',
                'handle' => $segments[1],
            ];
        }

        $host = (string) (parse_url($url, PHP_URL_HOST) ?: $url);

        return ['label' => $host];
    }

    /**
     * @return ?array{status: string, message: string}
     */
    private function detectScrapingBlock(int $statusCode, string $body, string $effectiveUrl, string $platform): ?array
    {
        $lowerUrl = strtolower($effectiveUrl);
        $lowerBody = strtolower(mb_substr($body, 0, 12000));
        $platformName = ucfirst(str_replace('_', ' ', $platform));

        if ($statusCode === 429) {
            return [
                'status' => 'rate_limited',
                'message' => "{$platformName} rate-limited automated requests (HTTP 429). We kept your verified URL/handle and skipped guessing page contents.",
            ];
        }

        if (in_array($statusCode, [401, 403, 999], true)) {
            return [
                'status' => 'blocked_by_site',
                'message' => "{$platformName} blocked automated scraping (HTTP {$statusCode}). We preserved your verified link and searched public web snippets instead.",
            ];
        }

        if (str_contains($lowerUrl, '/accounts/login') || str_contains($lowerUrl, '/login') || str_contains($lowerUrl, '/authwall') || str_contains($lowerUrl, '/checkpoint')) {
            return [
                'status' => 'login_required',
                'message' => "{$platformName} redirected to a login wall. We preserved your profile link; paste your bio or upload a PDF/photo if you want extra details included.",
            ];
        }

        $blockMarkers = [
            'log in to instagram',
            'log into facebook',
            'join linkedin',
            'sign in to x',
            'attention required! | cloudflare',
            'cf-browser-verification',
            'just a moment...',
            'verify you are human',
            'enable javascript and cookies to continue',
            'unusual traffic from your computer network',
        ];

        foreach ($blockMarkers as $marker) {
            if (str_contains($lowerBody, $marker)) {
                $status = str_contains($marker, 'log in') || str_contains($marker, 'sign in') || str_contains($marker, 'join ')
                    ? 'login_required'
                    : 'blocked_by_site';

                return [
                    'status' => $status,
                    'message' => "{$platformName} requires sign-in or anti-bot verification. We preserved your link cleanly without scraping login-wall boilerplate.",
                ];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $ld
     * @return array<int, array{key: string, value: string, quote: ?string, structured?: array<string, mixed>, confidence: float}>
     */
    private function extractFactsFromJsonLd(array $ld): array
    {
        $facts = [];
        $nodes = isset($ld['@graph']) && is_array($ld['@graph']) ? $ld['@graph'] : [$ld];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            if (! empty($node['name']) && is_string($node['name'])) {
                $facts[] = [
                    'key' => 'business_name',
                    'value' => trim($node['name']),
                    'quote' => 'JSON-LD Schema.org name',
                    'confidence' => 0.92,
                ];
            }

            if (! empty($node['description']) && is_string($node['description'])) {
                $facts[] = [
                    'key' => 'description',
                    'value' => trim($node['description']),
                    'quote' => 'JSON-LD Schema.org description',
                    'confidence' => 0.9,
                ];
            }

            if (! empty($node['telephone']) && is_string($node['telephone'])) {
                $facts[] = [
                    'key' => 'phone',
                    'value' => trim($node['telephone']),
                    'quote' => 'JSON-LD telephone: '.trim($node['telephone']),
                    'confidence' => 0.95,
                ];
            }

            if (! empty($node['email']) && is_string($node['email'])) {
                $facts[] = [
                    'key' => 'email',
                    'value' => trim($node['email']),
                    'quote' => 'JSON-LD email: '.trim($node['email']),
                    'confidence' => 0.95,
                ];
            }

            if (! empty($node['address'])) {
                $addr = $node['address'];
                if (is_string($addr)) {
                    $facts[] = [
                        'key' => 'address',
                        'value' => trim($addr),
                        'quote' => 'JSON-LD address',
                        'confidence' => 0.92,
                    ];
                } elseif (is_array($addr)) {
                    $formatted = implode(', ', array_filter([
                        $addr['streetAddress'] ?? null,
                        $addr['addressLocality'] ?? null,
                        $addr['addressRegion'] ?? null,
                        $addr['postalCode'] ?? null,
                    ]));
                    if ($formatted !== '') {
                        $facts[] = [
                            'key' => 'address',
                            'value' => $formatted,
                            'quote' => 'JSON-LD PostalAddress',
                            'confidence' => 0.95,
                        ];
                    }
                }
            }

            if (! empty($node['openingHours'])) {
                $hours = is_array($node['openingHours'])
                    ? implode('; ', array_filter($node['openingHours'], 'is_string'))
                    : (is_string($node['openingHours']) ? $node['openingHours'] : '');
                if ($hours !== '') {
                    $facts[] = [
                        'key' => 'hours',
                        'value' => $hours,
                        'quote' => 'JSON-LD openingHours',
                        'confidence' => 0.92,
                    ];
                }
            }
        }

        return $facts;
    }

    private function looksLikeGenericPlatformBoilerplate(string $text): bool
    {
        $lower = strtolower($text);

        return str_contains($lower, 'see instagram photos and videos')
            || str_contains($lower, 'create an account or log in')
            || str_contains($lower, 'find local businesses, view maps and get driving directions');
    }
}
