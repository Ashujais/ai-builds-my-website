<?php

namespace App\Services\Builder;

use App\Models\MediaAsset;
use App\Models\Project;
use App\Models\SectionRevision;
use App\Models\WebsiteSection;
use App\Services\Security\PromptInjectionGuard;

class FallbackWebsiteAssembler
{
    public function __construct(
        private readonly PromptInjectionGuard $injectionGuard,
    ) {}

    /**
     * Build a complete, editable, strictly fact-grounded website without external AI.
     *
     * @param  array<string, mixed>  $profile
     */
    public function assembleFullWebsite(Project $project, array $profile, string $mode = 'fallback'): void
    {
        $themeKey = $this->chooseThemeKey($project, $profile);
        $project->theme_key = $themeKey;
        $project->theme_config = config("builder.themes.{$themeKey}", config('builder.themes.editorial_warm'));
        $project->generation_mode = $mode;
        $project->save();

        $sections = $this->buildSectionDefinitions($project, $profile);

        foreach ($sections as $sortOrder => $def) {
            $existing = WebsiteSection::query()
                ->where('project_id', $project->id)
                ->where('section_key', $def['section_key'])
                ->first();

            if ($existing !== null) {
                $nextVersion = $existing->version + 1;
                $existing->update([
                    'title' => $def['title'],
                    'sort_order' => $sortOrder,
                    'is_visible' => $def['is_visible'],
                    'content' => $def['content'],
                    'source_citations' => $def['citations'],
                    'generation_mode' => $mode,
                    'version' => $nextVersion,
                ]);
                $section = $existing;
            } else {
                $nextVersion = 1;
                $section = WebsiteSection::create([
                    'project_id' => $project->id,
                    'section_key' => $def['section_key'],
                    'title' => $def['title'],
                    'sort_order' => $sortOrder,
                    'is_visible' => $def['is_visible'],
                    'content' => $def['content'],
                    'source_citations' => $def['citations'],
                    'generation_mode' => $mode,
                    'version' => $nextVersion,
                ]);
            }

            SectionRevision::create([
                'website_section_id' => $section->id,
                'version' => $nextVersion,
                'content' => $def['content'],
                'generation_mode' => $mode,
                'instruction' => $mode === 'fallback' ? 'Deterministic grounded assembly' : 'Initial generation',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<int, array{section_key: string, title: string, is_visible: bool, content: array<string, mixed>, citations: array<int, string>}>
     */
    public function buildSectionDefinitions(Project $project, array $profile): array
    {
        $name = (string) (data_get($profile, 'business_name.value') ?: $project->displayName());
        $city = data_get($profile, 'city.value') ?: $project->city;
        $category = data_get($profile, 'category.value');
        $description = data_get($profile, 'description.value');
        $phone = data_get($profile, 'phone.value');
        $email = data_get($profile, 'email.value');
        $address = data_get($profile, 'address.value');
        $hours = data_get($profile, 'hours.value');
        $googleUrl = $this->injectionGuard->sanitizeSafeUrl(data_get($profile, 'google_business_url.value'));
        $websiteUrl = $this->injectionGuard->sanitizeSafeUrl(data_get($profile, 'website.value'));
        $services = is_array($profile['services'] ?? null) ? $profile['services'] : [];
        $highlights = is_array($profile['highlights'] ?? null) ? $profile['highlights'] : [];
        $socialLinks = is_array($profile['social_links'] ?? null) ? $profile['social_links'] : [];

        $media = $project->mediaAssets()->orderBy('sort_order')->orderBy('id')->get();
        /** @var ?MediaAsset $heroPhoto */
        $heroPhoto = $media->firstWhere('usage_role', 'hero') ?: $media->firstWhere('usage_role', '!=', 'menu_scan');
        $galleryPhotos = $media->filter(fn (MediaAsset $m) => $m->usage_role !== 'menu_scan')->values();

        // Hero CTA strictly derived from verified contact points or available sections
        $ctaLabel = 'Get in Touch';
        $ctaHref = '#contact';
        if ($phone) {
            $ctaLabel = 'Call Us';
            $ctaHref = 'tel:'.preg_replace('/[^+\d]/', '', (string) $phone);
        } elseif ($services !== []) {
            $ctaLabel = 'View Pricing & Services';
            $ctaHref = '#services';
        }

        $subheadlineParts = array_filter([
            $category ? (string) $category : null,
            $city ? "Serving {$city}" : null,
        ]);
        $subheadline = $description
            ? mb_substr((string) $description, 0, 180)
            : ($subheadlineParts !== [] ? implode(' · ', $subheadlineParts) : 'Welcome to '.$name);

        $heroCitations = array_values(array_unique(array_merge(
            data_get($profile, 'business_name.sources', []),
            data_get($profile, 'city.sources', []),
            data_get($profile, 'category.sources', [])
        )));

        $aboutParagraphs = [];
        if ($description) {
            $aboutParagraphs[] = (string) $description;
        } elseif ($city || $category) {
            $aboutParagraphs[] = trim($name.($category ? " specializes in {$category}" : '').($city ? " in {$city}" : '').'.');
        }

        $aboutFacts = array_values(array_filter(array_map(
            fn ($h) => is_array($h) && ! empty($h['text']) ? (string) $h['text'] : null,
            $highlights
        )));

        $galleryItems = $galleryPhotos->map(fn (MediaAsset $asset) => [
            'media_asset_id' => $asset->id,
            'url' => $asset->publicUrl(),
            'caption' => $asset->caption ?: '',
            'alt' => $asset->alt_text ?: "{$name} photo",
        ])->all();

        $cleanSocials = [];
        foreach ($socialLinks as $link) {
            if (! is_array($link)) {
                continue;
            }
            $safe = $this->injectionGuard->sanitizeSafeUrl($link['url'] ?? null);
            if ($safe === null) {
                continue;
            }
            $cleanSocials[] = [
                'platform' => (string) ($link['platform'] ?? 'website'),
                'url' => $safe,
                'handle' => $link['handle'] ?? null,
            ];
        }

        return [
            [
                'section_key' => 'hero',
                'title' => 'Hero Banner',
                'is_visible' => true,
                'content' => [
                    'eyebrow' => $category ?: ($city ?: ''),
                    'headline' => $name,
                    'subheadline' => $subheadline,
                    'cta_label' => $ctaLabel,
                    'cta_href' => $ctaHref,
                    'secondary_cta_label' => $services !== [] ? 'See Menu & Rates' : '',
                    'secondary_cta_href' => $services !== [] ? '#services' : '',
                    'hero_media_id' => $heroPhoto?->id,
                    'hero_image_url' => $heroPhoto?->publicUrl(),
                ],
                'citations' => $heroCitations,
            ],
            [
                'section_key' => 'about',
                'title' => 'About',
                'is_visible' => $aboutParagraphs !== [] || $aboutFacts !== [],
                'content' => [
                    'heading' => "About {$name}",
                    'paragraphs' => $aboutParagraphs,
                    'highlights' => $aboutFacts,
                ],
                'citations' => array_values(array_unique(data_get($profile, 'description.sources', []))),
            ],
            [
                'section_key' => 'services',
                'title' => 'Services & Price List',
                'is_visible' => $services !== [],
                'content' => [
                    'heading' => 'Services & Pricing',
                    'intro' => $services !== [] ? 'Verified offerings and rates from submitted business information.' : '',
                    'items' => array_map(fn ($item) => [
                        'category' => (string) ($item['category'] ?? 'General'),
                        'name' => (string) ($item['name'] ?? ''),
                        'price' => (string) ($item['price'] ?? ''),
                        'description' => (string) ($item['description'] ?? ''),
                    ], $services),
                ],
                'citations' => array_values(array_unique(array_filter(array_column($services, 'source')))),
            ],
            [
                'section_key' => 'gallery',
                'title' => 'Photo Gallery',
                'is_visible' => $galleryItems !== [],
                'content' => [
                    'heading' => 'Gallery',
                    'intro' => '',
                    'photos' => $galleryItems,
                ],
                'citations' => $galleryItems !== [] ? ['Uploaded Business Photos'] : [],
            ],
            [
                'section_key' => 'contact',
                'title' => 'Hours & Contact',
                'is_visible' => true,
                'content' => [
                    'heading' => 'Visit & Contact',
                    'phone' => $phone ? (string) $phone : '',
                    'email' => $email ? (string) $email : '',
                    'address' => $address ? (string) $address : '',
                    'city' => $city ? (string) $city : '',
                    'hours' => $hours ? (string) $hours : '',
                    'google_maps_url' => $googleUrl ?: '',
                    'external_website' => $websiteUrl ?: '',
                ],
                'citations' => array_values(array_unique(array_merge(
                    data_get($profile, 'phone.sources', []),
                    data_get($profile, 'email.sources', []),
                    data_get($profile, 'address.sources', []),
                    data_get($profile, 'hours.sources', [])
                ))),
            ],
            [
                'section_key' => 'footer',
                'title' => 'Footer & Socials',
                'is_visible' => true,
                'content' => [
                    'business_name' => $name,
                    'tagline' => $city ? "{$name} · {$city}" : $name,
                    'social_links' => $cleanSocials,
                    'google_maps_url' => $googleUrl ?: '',
                ],
                'citations' => array_values(array_unique(array_filter(array_column($socialLinks, 'source')))),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    public function chooseThemeKey(Project $project, array $profile): string
    {
        if (! empty($project->theme_key) && array_key_exists($project->theme_key, config('builder.themes', []))) {
            // Keep explicit choice if not default or match category if still default
            if ($project->sections()->exists()) {
                return $project->theme_key;
            }
        }

        $haystack = strtolower(implode(' ', array_filter([
            (string) data_get($profile, 'business_name.value'),
            (string) data_get($profile, 'category.value'),
            (string) data_get($profile, 'description.value'),
        ])));

        if (preg_match('/\b(florist|flower|spa|massage|wellness|yoga|botanical|organic|garden|tea|herbal)\b/', $haystack)) {
            return 'botanical_craft';
        }
        if (preg_match('/\b(barber|atelier|bistro|wine|cocktail|steakhouse|architecture|luxury|jewelry|tailor)\b/', $haystack)) {
            return 'midnight_atelier';
        }
        if (preg_match('/\b(dental|clinic|repair|plumbing|tech|software|consulting|law|accounting|auto|gym|fitness|salon)\b/', $haystack)) {
            return 'modern_studio';
        }

        return 'editorial_warm';
    }
}
