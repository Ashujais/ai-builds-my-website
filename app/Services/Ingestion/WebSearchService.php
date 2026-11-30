<?php

namespace App\Services\Ingestion;

use App\Services\Security\PromptInjectionGuard;
use Illuminate\Support\Facades\Http;

class WebSearchService
{
    public function __construct(
        private readonly PromptInjectionGuard $injectionGuard,
    ) {}

    /**
     * Search public web & OpenStreetMap Nominatim for a business name + city (and/or blocked handles).
     *
     * @return array{
     *     candidates: array<int, array<string, mixed>>,
     *     results: array<int, array{source_type: string, label: string, url: ?string, excerpt: string, facts: array<int, array<string, mixed>>, security_flags: array<int, array<string, mixed>>}>,
     *     status_messages: array<int, string>
     * }
     */
    public function searchBusiness(string $businessName, ?string $city = null, array $extraQueries = []): array
    {
        $results = [];
        $candidates = [];
        $statusMessages = [];

        if (! config('builder.web_search.enabled', true)) {
            return [
                'candidates' => [],
                'results' => [],
                'status_messages' => ['Web search is disabled in configuration.'],
            ];
        }

        $cleanName = trim($businessName);
        $cleanCity = $city !== null ? trim($city) : null;

        if ($cleanName !== '') {
            // 1. OpenStreetMap Nominatim structured local business lookup
            $osm = $this->searchNominatim($cleanName, $cleanCity);
            $candidates = array_merge($candidates, $osm['candidates']);
            $results = array_merge($results, $osm['results']);
            if ($osm['status'] !== null) {
                $statusMessages[] = $osm['status'];
            }

            // 2. DuckDuckGo public HTML search
            $query = trim($cleanName.($cleanCity ? " {$cleanCity}" : ''));
            $ddg = $this->searchDuckDuckGo($query);
            $candidates = array_merge($candidates, $ddg['candidates']);
            $results = array_merge($results, $ddg['results']);
            if ($ddg['status'] !== null) {
                $statusMessages[] = $ddg['status'];
            }
        }

        // Fallback search for blocked social handles / place names if primary name wasn't enough
        foreach (array_slice(array_unique(array_filter($extraQueries)), 0, 2) as $extraQuery) {
            $ddgExtra = $this->searchDuckDuckGo($extraQuery);
            $results = array_merge($results, $ddgExtra['results']);
            $candidates = array_merge($candidates, $ddgExtra['candidates']);
        }

        return [
            'candidates' => $this->clusterCandidates($candidates),
            'results' => $results,
            'status_messages' => $statusMessages,
        ];
    }

    /**
     * @return array{candidates: array<int, array<string, mixed>>, results: array<int, array<string, mixed>>, status: ?string}
     */
    private function searchNominatim(string $businessName, ?string $city): array
    {
        $query = trim($businessName.($city ? ", {$city}" : ''));

        try {
            $response = Http::timeout(8)
                ->withHeaders([
                    'User-Agent' => 'SiteForgeAI/1.0 (Laravel Local Business Website Builder)',
                    'Accept' => 'application/json',
                ])
                ->get('https://nominatim.openstreetmap.org/search', [
                    'q' => $query,
                    'format' => 'jsonv2',
                    'addressdetails' => 1,
                    'extratags' => 1,
                    'namedetails' => 1,
                    'limit' => 6,
                ]);

            if (! $response->successful()) {
                return ['candidates' => [], 'results' => [], 'status' => 'OpenStreetMap directory lookup returned HTTP '.$response->status().'.'];
            }

            $places = $response->json();
            if (! is_array($places) || $places === []) {
                return ['candidates' => [], 'results' => [], 'status' => null];
            }

            $candidates = [];
            $results = [];

            foreach ($places as $place) {
                if (! is_array($place)) {
                    continue;
                }

                $class = (string) ($place['class'] ?? '');
                $type = (string) ($place['type'] ?? '');
                // Filter out pure street/administrative boundary matches unless named
                if (in_array($class, ['boundary', 'highway'], true)) {
                    continue;
                }

                $name = trim((string) ($place['name'] ?? ($place['namedetails']['name'] ?? '')));
                $displayName = trim((string) ($place['display_name'] ?? ''));
                if ($name === '' && $displayName === '') {
                    continue;
                }

                $addr = is_array($place['address'] ?? null) ? $place['address'] : [];
                $extra = is_array($place['extratags'] ?? null) ? $place['extratags'] : [];

                $formattedAddress = implode(', ', array_filter([
                    trim(($addr['house_number'] ?? '').' '.($addr['road'] ?? '')),
                    $addr['suburb'] ?? $addr['neighbourhood'] ?? null,
                    $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? null,
                    $addr['state'] ?? null,
                    $addr['postcode'] ?? null,
                ]));
                $formattedAddress = $formattedAddress !== '' ? $formattedAddress : $displayName;

                $phone = $extra['phone'] ?? $extra['contact:phone'] ?? null;
                $website = $this->injectionGuard->sanitizeSafeUrl($extra['website'] ?? $extra['contact:website'] ?? null);
                $email = $extra['email'] ?? $extra['contact:email'] ?? null;
                $hours = $extra['opening_hours'] ?? null;
                $category = ucwords(str_replace('_', ' ', $extra['cuisine'] ?? $type ?: $class));

                $osmUrl = isset($place['osm_type'], $place['osm_id'])
                    ? 'https://www.openstreetmap.org/'.$place['osm_type'].'/'.$place['osm_id']
                    : null;

                $facts = [];
                if ($name !== '') {
                    $facts[] = ['key' => 'business_name', 'value' => $name, 'quote' => $displayName, 'confidence' => 0.85];
                }
                if ($formattedAddress !== '') {
                    $facts[] = ['key' => 'address', 'value' => $formattedAddress, 'quote' => $displayName, 'confidence' => 0.88];
                }
                if (is_string($phone) && trim($phone) !== '') {
                    $facts[] = ['key' => 'phone', 'value' => trim($phone), 'quote' => 'OpenStreetMap phone tag', 'confidence' => 0.88];
                }
                if ($website !== null) {
                    $facts[] = ['key' => 'website', 'value' => $website, 'quote' => 'OpenStreetMap website tag', 'confidence' => 0.88];
                }
                if (is_string($email) && trim($email) !== '') {
                    $facts[] = ['key' => 'email', 'value' => trim($email), 'quote' => 'OpenStreetMap email tag', 'confidence' => 0.88];
                }
                if (is_string($hours) && trim($hours) !== '') {
                    $facts[] = ['key' => 'hours', 'value' => trim($hours), 'quote' => 'OpenStreetMap opening_hours', 'confidence' => 0.85];
                }
                if ($category !== '') {
                    $facts[] = ['key' => 'category', 'value' => $category, 'quote' => 'OpenStreetMap category', 'confidence' => 0.8];
                }

                $candidateId = 'osm_'.($place['place_id'] ?? md5($displayName));
                $candidates[] = [
                    'candidate_id' => $candidateId,
                    'name' => $name ?: $businessName,
                    'category' => $category ?: null,
                    'address' => $formattedAddress,
                    'city' => $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? $city,
                    'phone' => is_string($phone) ? trim($phone) : null,
                    'website' => $website,
                    'hours' => is_string($hours) ? trim($hours) : null,
                    'snippet' => $displayName,
                    'source_url' => $osmUrl,
                    'source_label' => 'OpenStreetMap Directory',
                ];

                $results[] = [
                    'source_type' => 'osm_directory',
                    'label' => 'OpenStreetMap: '.($name ?: $businessName),
                    'url' => $osmUrl,
                    'candidate_id' => $candidateId,
                    'excerpt' => implode("\n", array_filter([
                        "Name: {$name}",
                        "Category: {$category}",
                        "Address: {$formattedAddress}",
                        $phone ? "Phone: {$phone}" : null,
                        $website ? "Website: {$website}" : null,
                        $hours ? "Hours: {$hours}" : null,
                    ])),
                    'facts' => $facts,
                    'security_flags' => [],
                ];
            }

            return ['candidates' => $candidates, 'results' => $results, 'status' => null];
        } catch (\Throwable $e) {
            return ['candidates' => [], 'results' => [], 'status' => 'OpenStreetMap directory lookup unavailable ('.$e->getMessage().').'];
        }
    }

    /**
     * @return array{candidates: array<int, array<string, mixed>>, results: array<int, array<string, mixed>>, status: ?string}
     */
    private function searchDuckDuckGo(string $query): array
    {
        try {
            $response = Http::timeout(8)
                ->withHeaders([
                    'User-Agent' => (string) config('builder.web_search.user_agent'),
                    'Accept-Language' => 'en-US,en;q=0.9',
                ])
                ->asForm()
                ->post('https://html.duckduckgo.com/html/', ['q' => $query]);

            if (! $response->successful()) {
                return ['candidates' => [], 'results' => [], 'status' => 'Web search returned HTTP '.$response->status().'.'];
            }

            $html = $response->body();
            if (str_contains(strtolower($html), 'anomaly-modal') || str_contains(strtolower($html), 'bots use duckduckgo')) {
                return ['candidates' => [], 'results' => [], 'status' => 'DuckDuckGo web search rate-limited automated query.'];
            }

            libxml_use_internal_errors(true);
            $dom = new \DOMDocument('1.0', 'UTF-8');
            $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
            libxml_clear_errors();

            $xpath = new \DOMXPath($dom);
            $nodes = $xpath->query('//div[contains(@class,"result")]');

            $results = [];
            $candidates = [];

            if ($nodes) {
                foreach ($nodes as $idx => $node) {
                    if ($idx >= 6 || ! $node instanceof \DOMElement) {
                        break;
                    }

                    $titleNode = $xpath->query('.//a[contains(@class,"result__a")]', $node)->item(0);
                    $snippetNode = $xpath->query('.//*[contains(@class,"result__snippet")]', $node)->item(0);
                    if (! $titleNode instanceof \DOMElement) {
                        continue;
                    }

                    $rawTitle = trim($titleNode->textContent);
                    $rawSnippet = $snippetNode ? trim($snippetNode->textContent) : '';
                    $rawHref = trim($titleNode->getAttribute('href'));
                    $resolvedUrl = $this->resolveDuckDuckGoRedirect($rawHref);
                    $safeUrl = $this->injectionGuard->sanitizeSafeUrl($resolvedUrl);

                    $cleanTitleCheck = $this->injectionGuard->sanitizeText($rawTitle, 'Web Search Result');
                    $cleanSnippetCheck = $this->injectionGuard->sanitizeText($rawSnippet, 'Web Search Snippet');
                    $flags = array_merge($cleanTitleCheck['flags'], $cleanSnippetCheck['flags']);

                    $title = $cleanTitleCheck['sanitized'];
                    $snippet = $cleanSnippetCheck['sanitized'];

                    if ($title === '' && $snippet === '') {
                        continue;
                    }

                    $host = $safeUrl ? (parse_url($safeUrl, PHP_URL_HOST) ?: 'Web') : 'Web';
                    $candidateId = 'web_'.md5($safeUrl ?: $title);

                    $facts = $this->extractContactFactsFromSnippet($snippet, $title);
                    if ($safeUrl !== null && ! $this->isAggregatorHost($host)) {
                        $facts[] = ['key' => 'website', 'value' => $safeUrl, 'quote' => $title, 'confidence' => 0.72];
                    }

                    $candidates[] = [
                        'candidate_id' => $candidateId,
                        'name' => trim((string) preg_split('/\s+[|\-–—]\s+/', $title)[0]) ?: $title,
                        'category' => null,
                        'address' => $this->firstFactValue($facts, 'address'),
                        'city' => null,
                        'phone' => $this->firstFactValue($facts, 'phone'),
                        'website' => $safeUrl,
                        'hours' => null,
                        'snippet' => $snippet,
                        'source_url' => $safeUrl,
                        'source_label' => "Web Search ({$host})",
                    ];

                    $results[] = [
                        'source_type' => 'web_search',
                        'label' => "Web: {$host}",
                        'url' => $safeUrl,
                        'candidate_id' => $candidateId,
                        'excerpt' => trim("{$title}\n{$snippet}"),
                        'facts' => $facts,
                        'security_flags' => $flags,
                    ];
                }
            }

            return ['candidates' => $candidates, 'results' => $results, 'status' => null];
        } catch (\Throwable $e) {
            return ['candidates' => [], 'results' => [], 'status' => 'Web search request failed ('.$e->getMessage().').'];
        }
    }

    private function resolveDuckDuckGoRedirect(string $href): string
    {
        if (str_contains($href, 'uddg=')) {
            $queryStr = (string) parse_url($href, PHP_URL_QUERY);
            parse_str($queryStr, $params);
            if (! empty($params['uddg']) && is_string($params['uddg'])) {
                return $params['uddg'];
            }
        }
        if (str_starts_with($href, '//')) {
            return 'https:'.$href;
        }

        return $href;
    }

    private function isAggregatorHost(string $host): bool
    {
        $host = strtolower($host);
        foreach (['yelp.com', 'facebook.com', 'instagram.com', 'tripadvisor.', 'mapquest.', 'yellowpages.', 'linkedin.com'] as $agg) {
            if (str_contains($host, $agg)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{key: string, value: string, quote: string, confidence: float}>
     */
    private function extractContactFactsFromSnippet(string $snippet, string $title): array
    {
        $facts = [];
        $combined = "{$title}\n{$snippet}";

        if (preg_match('/(?:\+?\d{1,3}[\s.-]?)?(?:\(\d{3}\)|\d{3})[\s.-]?\d{3}[\s.-]?\d{4}/', $combined, $m)) {
            $facts[] = [
                'key' => 'phone',
                'value' => trim($m[0]),
                'quote' => trim($m[0]),
                'confidence' => 0.75,
            ];
        }

        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $combined, $m)) {
            $facts[] = [
                'key' => 'email',
                'value' => strtolower(trim($m[0])),
                'quote' => trim($m[0]),
                'confidence' => 0.78,
            ];
        }

        if (preg_match('/\b\d{1,5}\s+[A-Za-z0-9.\' ]{3,40}\s+(?:St|Street|Ave|Avenue|Rd|Road|Blvd|Boulevard|Ln|Lane|Dr|Drive|Way|Ct|Court|Pkwy|Parkway|Pl|Place)\b(?:[.,\s]+[A-Za-z ]{2,25})?/i', $combined, $m)) {
            $facts[] = [
                'key' => 'address',
                'value' => trim($m[0], " \t\n\r\0\x0B.,"),
                'quote' => trim($m[0]),
                'confidence' => 0.72,
            ];
        }

        return $facts;
    }

    /**
     * @param  array<int, array<string, mixed>>  $facts
     */
    private function firstFactValue(array $facts, string $key): ?string
    {
        foreach ($facts as $fact) {
            if (($fact['key'] ?? '') === $key) {
                return (string) $fact['value'];
            }
        }

        return null;
    }

    /**
     * Deduplicate near-identical business candidates while preserving genuinely distinct entities.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    private function clusterCandidates(array $candidates): array
    {
        $clustered = [];
        foreach ($candidates as $candidate) {
            $addrKey = strtolower((string) preg_replace('/[^a-z0-9]/', '', (string) ($candidate['address'] ?? '')));
            $hostKey = ! empty($candidate['website']) ? strtolower((string) parse_url((string) $candidate['website'], PHP_URL_HOST)) : '';
            $hostKey = preg_replace('/^www\./', '', $hostKey);

            $merged = false;
            foreach ($clustered as &$existing) {
                $existingAddr = strtolower((string) preg_replace('/[^a-z0-9]/', '', (string) ($existing['address'] ?? '')));
                $existingHost = ! empty($existing['website']) ? strtolower((string) parse_url((string) $existing['website'], PHP_URL_HOST)) : '';
                $existingHost = preg_replace('/^www\./', '', $existingHost);

                $sameAddress = $addrKey !== '' && $existingAddr !== '' && ($addrKey === $existingAddr || str_contains($addrKey, $existingAddr) || str_contains($existingAddr, $addrKey));
                $sameHost = $hostKey !== '' && $existingHost !== '' && $hostKey === $existingHost && ! $this->isAggregatorHost($hostKey);

                if ($sameAddress || $sameHost) {
                    $existing['phone'] = $existing['phone'] ?: $candidate['phone'];
                    $existing['website'] = $existing['website'] ?: $candidate['website'];
                    $existing['address'] = $existing['address'] ?: $candidate['address'];
                    $existing['hours'] = $existing['hours'] ?: $candidate['hours'];
                    $existing['category'] = $existing['category'] ?: $candidate['category'];
                    $merged = true;

                    break;
                }
            }
            unset($existing);

            if (! $merged) {
                $clustered[] = $candidate;
            }
        }

        return $clustered;
    }
}
