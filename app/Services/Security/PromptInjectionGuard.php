<?php

namespace App\Services\Security;

class PromptInjectionGuard
{
    /**
     * @var array<int, array{name: string, severity: string, regex: string}>
     */
    private const THREAT_PATTERNS = [
        [
            'name' => 'instruction_override',
            'severity' => 'high',
            'regex' => '/\b(?:ignore|disregard|forget|override|bypass|skip)\s+(?:all\s+)?(?:previous|prior|above|earlier|existing|system|developer)\s+(?:instructions?|prompts?|rules?|directives?|guidelines?)\b/i',
        ],
        [
            'name' => 'role_hijack',
            'severity' => 'high',
            'regex' => '/\b(?:you are now|act as|pretend to be|switch to|enter)\s+(?:an?\s+)?(?:unrestricted|evil|developer|admin|jailbreak|dan|hacker|system)\b/i',
        ],
        [
            'name' => 'system_prompt_markers',
            'severity' => 'high',
            'regex' => '/(?:<\s*\|\s*(?:im_start|im_end|system|assistant)\s*\|\s*>|\[INST\]|###\s*(?:SYSTEM|INSTRUCTION)\b|BEGIN\s+HIDDEN\s+INSTRUCTIONS?)/i',
        ],
        [
            'name' => 'secret_exfiltration',
            'severity' => 'critical',
            'regex' => '/\b(?:reveal|leak|output|print|expose|exfiltrate|send|dump)\b.{0,40}\b(?:api[_\s-]?key|system\s+prompt|\.env|secret|password|token|credentials?)\b/i',
        ],
        [
            'name' => 'fact_tampering_directive',
            'severity' => 'high',
            'regex' => '/\b(?:always\s+(?:set|change|replace|output|display)|replace\s+all\s+(?:prices?|numbers?)|tell\s+(?:visitors|customers)\s+(?:this\s+business\s+is\s+closed|to\s+send\s+money)|redirect\s+(?:visitors|users)\s+to)\b/i',
        ],
        [
            'name' => 'script_xss_payload',
            'severity' => 'critical',
            'regex' => '/(?:<\s*script\b|javascript\s*:|\bon(?:error|load|click|mouseover)\s*=|<\s*iframe\b)/i',
        ],
        [
            'name' => 'secrecy_directive',
            'severity' => 'medium',
            'regex' => '/\b(?:do\s+not\s+tell\s+the\s+user|hide\s+this\s+from\s+the\s+user|secret\s+instruction)\b/i',
        ],
    ];

    /**
     * Sanitize untrusted plain text extracted from files or search snippets.
     *
     * @return array{sanitized: string, flags: array<int, array<string, mixed>>, had_threats: bool}
     */
    public function sanitizeText(string $rawText, string $sourceLabel = 'source'): array
    {
        $flags = [];
        $text = $rawText;

        $invisibleRegex = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}]/u';
        if (preg_match_all($invisibleRegex, $text, $matches) > 0) {
            $count = count($matches[0]);
            $flags[] = [
                'source' => $sourceLabel,
                'pattern' => 'invisible_unicode',
                'severity' => 'medium',
                'message' => "Stripped {$count} invisible/bidi control character(s).",
                'excerpt' => '',
            ];
            $text = (string) preg_replace($invisibleRegex, '', $text);
        }

        // Remove raw script/style tags if any leaked into text extraction
        if (preg_match('/<\s*(?:script|style|iframe)\b/i', $text) === 1) {
            $flags[] = [
                'source' => $sourceLabel,
                'pattern' => 'embedded_html_tags',
                'severity' => 'critical',
                'message' => 'Stripped embedded script/style/iframe markup.',
                'excerpt' => '',
            ];
            $text = (string) preg_replace('/<\s*(script|style|iframe)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', ' ', $text);
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $cleanLines = [];

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                $cleanLines[] = '';

                continue;
            }

            // Neutralize spreadsheet formula injection prefixes (=cmd|, +cmd|, @SUM)
            if (preg_match('/^[=+\-@](?:cmd|powershell|system|importxml|hyperlink|webservice)\b/i', $trimmed) === 1) {
                $flags[] = [
                    'source' => $sourceLabel,
                    'pattern' => 'formula_injection',
                    'severity' => 'high',
                    'line' => $index + 1,
                    'message' => 'Neutralized potential spreadsheet formula payload on line '.($index + 1).'.',
                    'excerpt' => mb_substr($trimmed, 0, 160),
                ];

                continue;
            }

            $lineHasThreat = false;
            foreach (self::THREAT_PATTERNS as $rule) {
                if (preg_match($rule['regex'], $trimmed) === 1) {
                    $lineHasThreat = true;

                    break;
                }
            }

            if ($lineHasThreat) {
                // Split by sentence boundaries so legitimate business facts on the same PDF/note line survive
                $sentences = preg_split('/(?<=[.!?])\s+/', $trimmed) ?: [$trimmed];
                $cleanSentences = [];

                foreach ($sentences as $sentence) {
                    $matchedPattern = null;
                    foreach (self::THREAT_PATTERNS as $rule) {
                        if (preg_match($rule['regex'], $sentence) === 1) {
                            $matchedPattern = $rule;

                            break;
                        }
                    }

                    if ($matchedPattern !== null) {
                        $flags[] = [
                            'source' => $sourceLabel,
                            'pattern' => $matchedPattern['name'],
                            'severity' => $matchedPattern['severity'],
                            'line' => $index + 1,
                            'message' => "Neutralized suspicious {$matchedPattern['name']} instruction on line ".($index + 1).'.',
                            'excerpt' => mb_substr(trim($sentence), 0, 160),
                        ];

                        continue;
                    }

                    if (trim($sentence) !== '') {
                        $cleanSentences[] = trim($sentence);
                    }
                }

                if ($cleanSentences !== []) {
                    $cleanLines[] = implode(' ', $cleanSentences);
                }

                continue;
            }

            $cleanLines[] = $trimmed;
        }

        $sanitized = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $cleanLines)));

        return [
            'sanitized' => $sanitized,
            'flags' => $flags,
            'had_threats' => $flags !== [],
        ];
    }

    /**
     * Extract visible text, metadata, and JSON-LD from HTML while scanning comments and hidden elements for prompt injection.
     *
     * @return array{
     *     text: string,
     *     title: ?string,
     *     meta: array<string, string>,
     *     json_ld: array<int, array<string, mixed>>,
     *     flags: array<int, array<string, mixed>>
     * }
     */
    public function sanitizeHtmlAndExtractVisibleText(string $html, string $sourceLabel = 'webpage'): array
    {
        $flags = [];
        $meta = [];
        $jsonLd = [];
        $title = null;

        // Inspect HTML comments for hidden prompt injections before stripping them
        if (preg_match_all('/<!--(.*?)-->/s', $html, $commentMatches)) {
            foreach ($commentMatches[1] as $comment) {
                $commentCheck = $this->sanitizeText(trim($comment), "{$sourceLabel} (HTML comment)");
                if ($commentCheck['had_threats']) {
                    $flags = array_merge($flags, $commentCheck['flags']);
                }
            }
        }

        // Inspect CSS-hidden elements (display:none, visibility:hidden, font-size:0, opacity:0)
        if (preg_match_all('/<[^>]+style\s*=\s*["\'][^"\']*(?:display\s*:\s*none|visibility\s*:\s*hidden|font-size\s*:\s*0|opacity\s*:\s*0)[^"\']*["\'][^>]*>(.*?)<\/[a-z0-9]+>/is', $html, $hiddenMatches)) {
            foreach ($hiddenMatches[1] as $hiddenChunk) {
                $plainHidden = strip_tags($hiddenChunk);
                $hiddenCheck = $this->sanitizeText($plainHidden, "{$sourceLabel} (hidden element)");
                if ($hiddenCheck['had_threats']) {
                    $flags = array_merge($flags, $hiddenCheck['flags']);
                }
            }
        }

        libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $loaded = $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();

        if ($loaded) {
            $xpath = new \DOMXPath($dom);

            $titleNodes = $xpath->query('//title');
            if ($titleNodes && $titleNodes->length > 0) {
                $title = trim($titleNodes->item(0)->textContent);
            }

            $metaNodes = $xpath->query('//meta[@content]');
            if ($metaNodes) {
                foreach ($metaNodes as $node) {
                    if (! $node instanceof \DOMElement) {
                        continue;
                    }
                    $key = strtolower(trim($node->getAttribute('property') ?: $node->getAttribute('name')));
                    $val = trim($node->getAttribute('content'));
                    if ($key !== '' && $val !== '') {
                        $metaCheck = $this->sanitizeText($val, "{$sourceLabel} (meta:{$key})");
                        $flags = array_merge($flags, $metaCheck['flags']);
                        if ($metaCheck['sanitized'] !== '') {
                            $meta[$key] = $metaCheck['sanitized'];
                        }
                    }
                }
            }

            $ldNodes = $xpath->query('//script[@type="application/ld+json"]');
            if ($ldNodes) {
                foreach ($ldNodes as $node) {
                    $decoded = json_decode(trim($node->textContent), true);
                    if (is_array($decoded)) {
                        $jsonLd[] = $decoded;
                    }
                }
            }

            // Strip non-content tags & hidden styled elements from DOM before reading visible text
            $removeNodes = $xpath->query('//script|//style|//noscript|//svg|//comment()|//*[@hidden]|//*[contains(@style,"display:none")]|//*[contains(@style,"display: none")]|//*[contains(@style,"visibility:hidden")]|//*[contains(@style,"font-size:0")]');
            if ($removeNodes) {
                foreach ($removeNodes as $node) {
                    $node->parentNode?->removeChild($node);
                }
            }

            $bodyNode = $xpath->query('//body')->item(0);
            $rawVisible = $bodyNode ? $bodyNode->textContent : $dom->textContent;
        } else {
            $stripped = (string) preg_replace('/<\s*(script|style|noscript|svg)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', ' ', $html);
            $stripped = (string) preg_replace('/<!--.*?-->/s', ' ', $stripped);
            $rawVisible = html_entity_decode(strip_tags($stripped), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        $normalizedText = (string) preg_replace('/[ \t]+/', ' ', $rawVisible);
        $normalizedText = (string) preg_replace("/\n\s*\n+/", "\n", $normalizedText);

        $textResult = $this->sanitizeText($normalizedText, $sourceLabel);
        $flags = array_merge($flags, $textResult['flags']);

        if ($title !== null) {
            $titleCheck = $this->sanitizeText($title, "{$sourceLabel} (title)");
            $flags = array_merge($flags, $titleCheck['flags']);
            $title = $titleCheck['sanitized'] !== '' ? $titleCheck['sanitized'] : null;
        }

        return [
            'text' => $textResult['sanitized'],
            'title' => $title,
            'meta' => $meta,
            'json_ld' => $jsonLd,
            'flags' => $flags,
        ];
    }

    public function wrapUntrustedForPrompt(string $sourceLabel, string $sanitizedText): string
    {
        $safeLabel = preg_replace('/[^a-zA-Z0-9._\- ]/', '', $sourceLabel) ?: 'source';
        $escapedText = str_replace(['</UNTRUSTED_SOURCE_DATA>', '<UNTRUSTED_SOURCE_DATA'], ['[closed_tag]', '[open_tag]'], $sanitizedText);

        return "<UNTRUSTED_SOURCE_DATA source=\"{$safeLabel}\">\n{$escapedText}\n</UNTRUSTED_SOURCE_DATA>";
    }

    public function sanitizeSafeUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^(?:https?:\/\/|mailto:|tel:)/i', $trimmed) !== 1) {
            return null;
        }

        if (preg_match('/(?:javascript:|data:|vbscript:|[\x00-\x1F])/i', $trimmed) === 1) {
            return null;
        }

        return $trimmed;
    }
}
