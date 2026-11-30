<?php

namespace App\Services\Builder;

use App\Models\GenerationLog;
use App\Models\Project;
use App\Models\SectionRevision;
use App\Models\WebsiteSection;
use App\Services\AI\GeminiClient;
use App\Services\Security\PromptInjectionGuard;

class WebsiteGeneratorService
{
    public function __construct(
        private readonly GeminiClient $geminiClient,
        private readonly FallbackWebsiteAssembler $fallbackAssembler,
        private readonly PromptInjectionGuard $injectionGuard,
    ) {}

    /**
     * Generate the full website using Gemini AI with strict fact-grounding and graceful deterministic fallback.
     *
     * @return array{mode: string, error: ?string}
     */
    public function generateFullWebsite(Project $project): array
    {
        $profile = is_array($project->verified_profile) ? $project->verified_profile : [];
        $baselineSections = $this->fallbackAssembler->buildSectionDefinitions($project, $profile);

        if (! $this->geminiClient->isConfigured()) {
            $reason = 'GEMINI_API_KEY is not set; assembled website deterministically from verified sources.';
            $this->fallbackAssembler->assembleFullWebsite($project, $profile, 'fallback');
            $project->update(['last_ai_error' => $reason]);

            GenerationLog::create([
                'project_id' => $project->id,
                'action' => 'full_site',
                'provider' => 'fallback',
                'model' => null,
                'status' => 'fallback_used',
                'duration_ms' => 0,
                'error_message' => $reason,
            ]);

            return ['mode' => 'fallback', 'error' => $reason];
        }

        $systemPrompt = <<<'PROMPT'
You are an expert small-business web copywriter and designer building a ready-to-publish website.
GOLDEN RULE — NEVER INVENT FACTS:
1. You may ONLY use facts present in VERIFIED_FACTS_JSON.
2. NEVER invent phone numbers, email addresses, street addresses, opening hours, prices, years in business, customer reviews, team names, certifications, or claims not supported by VERIFIED_FACTS_JSON.
3. If a field in VERIFIED_FACTS_JSON is null or empty (e.g. hours or phone), return "" (empty string) or [] for that field — do NOT put placeholders like "(555) 000-0000" or "Mon-Fri 9-5".
4. Preserve all exact prices, phone numbers, emails, addresses, and URLs verbatim.
5. Return ONLY valid JSON matching the exact schema requested.
PROMPT;

        $factsJson = json_encode($profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $themesList = implode(', ', array_keys(config('builder.themes', [])));
        $userPrompt = <<<PROMPT
Build polished, grounded website copy for this business based ONLY on VERIFIED_FACTS_JSON.

Available theme_key choices: {$themesList}

VERIFIED_FACTS_JSON:
{$factsJson}

Return JSON with this exact structure:
{
  "theme_key": "one of the available theme keys",
  "hero": {
    "eyebrow": "short verified category/city badge or empty string",
    "headline": "concise strong headline featuring the business name",
    "subheadline": "1-2 clear sentences strictly grounded in verified description/category/city",
    "cta_label": "short action label"
  },
  "about": {
    "heading": "section heading",
    "paragraphs": ["1 to 2 grounded paragraphs summarizing ONLY verified facts"],
    "highlights": ["up to 4 short factual bullet points strictly from verified facts"]
  },
  "services": {
    "heading": "Services & Pricing heading",
    "intro": "1 concise grounded sentence introducing their offerings (or empty string if no services)"
  },
  "gallery": {
    "heading": "Gallery heading",
    "intro": "1 short grounded sentence if photos exist, else empty string"
  },
  "contact": {
    "heading": "Visit & Contact heading"
  },
  "footer": {
    "tagline": "short grounded footer line"
  }
}
PROMPT;

        $aiResult = $this->geminiClient->generateStructuredJson($systemPrompt, $userPrompt, ['temperature' => 0.35]);

        if (! $aiResult['ok'] || ! is_array($aiResult['data'])) {
            $reason = $aiResult['error'] ?? 'AI generation failed unexpectedly.';
            $this->fallbackAssembler->assembleFullWebsite($project, $profile, 'fallback');
            $project->update(['last_ai_error' => $reason]);

            GenerationLog::create([
                'project_id' => $project->id,
                'action' => 'full_site',
                'provider' => 'gemini',
                'model' => $aiResult['model'],
                'status' => 'fallback_used',
                'duration_ms' => $aiResult['duration_ms'],
                'error_message' => $reason,
            ]);

            return ['mode' => 'fallback', 'error' => $reason];
        }

        $aiData = $aiResult['data'];
        $chosenTheme = (string) ($aiData['theme_key'] ?? '');
        if (! array_key_exists($chosenTheme, config('builder.themes', []))) {
            $chosenTheme = $this->fallbackAssembler->chooseThemeKey($project, $profile);
        }

        $project->theme_key = $chosenTheme;
        $project->theme_config = config("builder.themes.{$chosenTheme}", config('builder.themes.editorial_warm'));
        $project->generation_mode = 'gemini';
        $project->last_ai_error = null;
        $project->save();

        // Merge Gemini copy strictly over baseline verified structure (preserving verified contacts, prices, and photos)
        foreach ($baselineSections as $sortOrder => $def) {
            $key = $def['section_key'];
            $content = $def['content'];
            $aiSection = is_array($aiData[$key] ?? null) ? $aiData[$key] : [];

            $content = $this->mergeSanitizedCopy($key, $content, $aiSection);

            $existing = WebsiteSection::query()
                ->where('project_id', $project->id)
                ->where('section_key', $key)
                ->first();

            if ($existing !== null) {
                $nextVersion = $existing->version + 1;
                $existing->update([
                    'title' => $def['title'],
                    'sort_order' => $sortOrder,
                    'is_visible' => $def['is_visible'],
                    'content' => $content,
                    'source_citations' => $def['citations'],
                    'generation_mode' => 'gemini',
                    'version' => $nextVersion,
                ]);
                $section = $existing;
            } else {
                $nextVersion = 1;
                $section = WebsiteSection::create([
                    'project_id' => $project->id,
                    'section_key' => $key,
                    'title' => $def['title'],
                    'sort_order' => $sortOrder,
                    'is_visible' => $def['is_visible'],
                    'content' => $content,
                    'source_citations' => $def['citations'],
                    'generation_mode' => 'gemini',
                    'version' => $nextVersion,
                ]);
            }

            SectionRevision::create([
                'website_section_id' => $section->id,
                'version' => $nextVersion,
                'content' => $content,
                'generation_mode' => 'gemini',
                'instruction' => 'AI full website build',
            ]);
        }

        GenerationLog::create([
            'project_id' => $project->id,
            'action' => 'full_site',
            'provider' => 'gemini',
            'model' => $aiResult['model'],
            'status' => 'success',
            'duration_ms' => $aiResult['duration_ms'],
            'error_message' => null,
        ]);

        return ['mode' => 'gemini', 'error' => null];
    }

    /**
     * Regenerate a single section with AI while preserving verified factual fields and graceful failure handling.
     *
     * @return array{ok: bool, mode: string, error: ?string, section: WebsiteSection}
     */
    public function regenerateSection(Project $project, WebsiteSection $section, ?string $instruction = null): array
    {
        $profile = is_array($project->verified_profile) ? $project->verified_profile : [];
        $cleanInstruction = $instruction !== null
            ? $this->injectionGuard->sanitizeText($instruction, 'owner instruction')['sanitized']
            : '';

        if (! $this->geminiClient->isConfigured()) {
            $reason = 'GEMINI_API_KEY is not configured. Your current section was kept intact — edit fields directly or configure Gemini to regenerate with AI.';

            GenerationLog::create([
                'project_id' => $project->id,
                'action' => 'section_regenerate',
                'section_key' => $section->section_key,
                'provider' => 'fallback',
                'model' => null,
                'status' => 'failed',
                'duration_ms' => 0,
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'mode' => $section->generation_mode,
                'error' => $reason,
                'section' => $section,
            ];
        }

        $systemPrompt = <<<'PROMPT'
You are regenerating ONE section of a business website.
GOLDEN RULE — NEVER INVENT FACTS:
1. Only use verified facts from VERIFIED_FACTS_JSON.
2. Never add unverified phone numbers, addresses, hours, prices, reviews, or years.
3. Keep all prices, contact values, and URLs untouched; only improve copy/headings/framing as requested.
4. Return ONLY valid JSON representing the requested keys for this section.
PROMPT;

        $factsJson = json_encode($profile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $currentJson = json_encode($section->content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $schemaHint = $this->schemaHintForSection($section->section_key);
        $guidanceLine = $cleanInstruction !== '' ? "Owner style guidance: {$cleanInstruction}" : 'Improve clarity, warmth, and structure while remaining strictly factual.';

        $userPrompt = <<<PROMPT
Regenerate the "{$section->section_key}" section.
{$guidanceLine}

Current section JSON:
{$currentJson}

VERIFIED_FACTS_JSON:
{$factsJson}

Return JSON matching:
{$schemaHint}
PROMPT;

        $aiResult = $this->geminiClient->generateStructuredJson($systemPrompt, $userPrompt, ['temperature' => 0.45]);

        if (! $aiResult['ok'] || ! is_array($aiResult['data'])) {
            $reason = $aiResult['error'] ?? 'AI service failed during section regeneration.';

            $project->update(['last_ai_error' => $reason]);
            GenerationLog::create([
                'project_id' => $project->id,
                'action' => 'section_regenerate',
                'section_key' => $section->section_key,
                'provider' => 'gemini',
                'model' => $aiResult['model'],
                'status' => 'failed',
                'duration_ms' => $aiResult['duration_ms'],
                'error_message' => $reason,
            ]);

            return [
                'ok' => false,
                'mode' => $section->generation_mode,
                'error' => $reason.' Your existing section content was preserved safely.',
                'section' => $section,
            ];
        }

        $merged = $this->mergeSanitizedCopy($section->section_key, $section->content, $aiResult['data']);
        $nextVersion = $section->version + 1;

        $section->update([
            'content' => $merged,
            'generation_mode' => 'gemini',
            'version' => $nextVersion,
        ]);

        SectionRevision::create([
            'website_section_id' => $section->id,
            'version' => $nextVersion,
            'content' => $merged,
            'generation_mode' => 'gemini',
            'instruction' => $cleanInstruction !== '' ? $cleanInstruction : 'AI section regeneration',
        ]);

        $project->update(['last_ai_error' => null]);

        GenerationLog::create([
            'project_id' => $project->id,
            'action' => 'section_regenerate',
            'section_key' => $section->section_key,
            'provider' => 'gemini',
            'model' => $aiResult['model'],
            'status' => 'success',
            'duration_ms' => $aiResult['duration_ms'],
            'error_message' => null,
        ]);

        return [
            'ok' => true,
            'mode' => 'gemini',
            'error' => null,
            'section' => $section->fresh(),
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $ai
     * @return array<string, mixed>
     */
    private function mergeSanitizedCopy(string $sectionKey, array $base, array $ai): array
    {
        $cleanString = function (mixed $candidate, string $fallback): string {
            if (! is_string($candidate) || trim($candidate) === '') {
                return $fallback;
            }
            $sanitized = $this->injectionGuard->sanitizeText($candidate, 'AI output')['sanitized'];

            return $sanitized !== '' ? $sanitized : $fallback;
        };

        $cleanStringArray = function (mixed $candidate, array $fallback): array {
            if (! is_array($candidate)) {
                return $fallback;
            }
            $list = [];
            foreach ($candidate as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $sanitized = $this->injectionGuard->sanitizeText($item, 'AI output')['sanitized'];
                    if ($sanitized !== '') {
                        $list[] = $sanitized;
                    }
                }
            }

            return $list !== [] ? array_slice($list, 0, 6) : $fallback;
        };

        return match ($sectionKey) {
            'hero' => array_merge($base, [
                'eyebrow' => $cleanString($ai['eyebrow'] ?? null, (string) ($base['eyebrow'] ?? '')),
                'headline' => $cleanString($ai['headline'] ?? null, (string) ($base['headline'] ?? '')),
                'subheadline' => $cleanString($ai['subheadline'] ?? null, (string) ($base['subheadline'] ?? '')),
                'cta_label' => $cleanString($ai['cta_label'] ?? null, (string) ($base['cta_label'] ?? 'Contact Us')),
            ]),
            'about' => array_merge($base, [
                'heading' => $cleanString($ai['heading'] ?? null, (string) ($base['heading'] ?? 'About Us')),
                'paragraphs' => $cleanStringArray($ai['paragraphs'] ?? null, (array) ($base['paragraphs'] ?? [])),
                'highlights' => $cleanStringArray($ai['highlights'] ?? null, (array) ($base['highlights'] ?? [])),
            ]),
            'services' => array_merge($base, [
                'heading' => $cleanString($ai['heading'] ?? null, (string) ($base['heading'] ?? 'Services & Pricing')),
                'intro' => $cleanString($ai['intro'] ?? null, (string) ($base['intro'] ?? '')),
            ]),
            'gallery' => array_merge($base, [
                'heading' => $cleanString($ai['heading'] ?? null, (string) ($base['heading'] ?? 'Gallery')),
                'intro' => $cleanString($ai['intro'] ?? null, (string) ($base['intro'] ?? '')),
            ]),
            'contact' => array_merge($base, [
                'heading' => $cleanString($ai['heading'] ?? null, (string) ($base['heading'] ?? 'Visit & Contact')),
            ]),
            'footer' => array_merge($base, [
                'tagline' => $cleanString($ai['tagline'] ?? null, (string) ($base['tagline'] ?? '')),
            ]),
            default => $base,
        };
    }

    private function schemaHintForSection(string $sectionKey): string
    {
        return match ($sectionKey) {
            'hero' => '{"eyebrow": string, "headline": string, "subheadline": string, "cta_label": string}',
            'about' => '{"heading": string, "paragraphs": [string], "highlights": [string]}',
            'services' => '{"heading": string, "intro": string}',
            'gallery' => '{"heading": string, "intro": string}',
            'contact' => '{"heading": string}',
            'footer' => '{"tagline": string}',
            default => '{"heading": string}',
        };
    }
}
