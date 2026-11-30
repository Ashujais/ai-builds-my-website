<?php

namespace App\Http\Controllers;

use App\Models\MediaAsset;
use App\Models\Project;
use App\Models\ProjectSource;
use App\Models\SectionRevision;
use App\Models\WebsiteSection;
use App\Services\Builder\WebsiteGeneratorService;
use App\Services\Security\PromptInjectionGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class WebsiteSectionController extends Controller
{
    public function update(
        Request $request,
        Project $project,
        WebsiteSection $section,
        PromptInjectionGuard $injectionGuard
    ): RedirectResponse|JsonResponse {
        abort_unless($section->project_id === $project->id, 404);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:100'],
            'is_visible' => ['nullable', 'boolean'],
            'content' => ['required', 'array'],
        ]);

        $sanitizedContent = $this->sanitizeSectionContent($section->section_key, $validated['content'], $section->content, $injectionGuard);
        $nextVersion = $section->version + 1;

        $section->update([
            'title' => $validated['title'] ?? $section->title,
            'is_visible' => array_key_exists('is_visible', $validated) ? (bool) $validated['is_visible'] : $section->is_visible,
            'content' => $sanitizedContent,
            'generation_mode' => 'manual',
            'version' => $nextVersion,
        ]);

        SectionRevision::create([
            'website_section_id' => $section->id,
            'version' => $nextVersion,
            'content' => $sanitizedContent,
            'generation_mode' => 'manual',
            'instruction' => 'Owner edit',
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'section' => $section->fresh('revisions'),
                'message' => "{$section->title} saved.",
            ]);
        }

        return redirect()->route('projects.show', $project)->with('status', "{$section->title} updated.");
    }

    public function reorder(Request $request, Project $project): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['integer'],
        ]);

        foreach ($validated['order'] as $index => $sectionId) {
            WebsiteSection::query()
                ->where('project_id', $project->id)
                ->where('id', $sectionId)
                ->update(['sort_order' => $index]);
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('projects.show', $project)->with('status', 'Section order updated.');
    }

    public function regenerate(
        Request $request,
        Project $project,
        WebsiteSection $section,
        WebsiteGeneratorService $generator
    ): RedirectResponse|JsonResponse {
        abort_unless($section->project_id === $project->id, 404);

        $validated = $request->validate([
            'instruction' => ['nullable', 'string', 'max:400'],
        ]);

        $result = $generator->regenerateSection($project, $section, $validated['instruction'] ?? null);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $result['ok'],
                'error' => $result['error'],
                'section' => $result['section']->load('revisions'),
            ], $result['ok'] ? 200 : 503);
        }

        return redirect()->route('projects.show', $project)->with(
            $result['ok'] ? 'status' : 'warning',
            $result['ok'] ? "{$section->title} regenerated with AI." : ($result['error'] ?? 'AI regeneration unavailable.')
        );
    }

    public function revert(Request $request, Project $project, WebsiteSection $section, SectionRevision $revision): RedirectResponse|JsonResponse
    {
        abort_unless($section->project_id === $project->id && $revision->website_section_id === $section->id, 404);

        $nextVersion = $section->version + 1;
        $section->update([
            'content' => $revision->content,
            'generation_mode' => $revision->generation_mode,
            'version' => $nextVersion,
        ]);

        SectionRevision::create([
            'website_section_id' => $section->id,
            'version' => $nextVersion,
            'content' => $revision->content,
            'generation_mode' => $revision->generation_mode,
            'instruction' => "Reverted to v{$revision->version}",
        ]);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'section' => $section->fresh('revisions')]);
        }

        return redirect()->route('projects.show', $project)->with('status', "Reverted {$section->title} to version {$revision->version}.");
    }

    public function uploadMedia(Request $request, Project $project): RedirectResponse|JsonResponse
    {
        $request->validate([
            'photos' => ['required', 'array', 'max:10'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp,gif', 'max:15360'],
        ]);

        $created = [];
        foreach ($request->file('photos', []) as $photo) {
            $originalName = $photo->getClientOriginalName() ?: 'photo.jpg';
            $storedPath = $photo->store("projects/{$project->id}/media", 'public');
            $realPath = $photo->getRealPath();
            $dims = is_string($realPath) ? @getimagesize($realPath) : false;

            $source = ProjectSource::create([
                'project_id' => $project->id,
                'source_type' => 'photo_file',
                'label' => mb_substr($originalName, 0, 250),
                'file_path' => $storedPath,
                'mime_type' => $photo->getMimeType(),
                'file_size' => $photo->getSize(),
                'fetch_status' => 'extracted',
                'status_message' => 'Uploaded in studio.',
                'is_selected' => true,
            ]);

            $asset = MediaAsset::create([
                'project_id' => $project->id,
                'project_source_id' => $source->id,
                'disk' => 'public',
                'file_path' => $storedPath,
                'original_name' => mb_substr($originalName, 0, 250),
                'mime_type' => $photo->getMimeType(),
                'width' => is_array($dims) ? $dims[0] : null,
                'height' => is_array($dims) ? $dims[1] : null,
                'usage_role' => 'gallery',
                'sort_order' => $project->mediaAssets()->count(),
            ]);

            $created[] = $asset;
        }

        $this->syncGallerySectionFromMedia($project);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'assets' => $created]);
        }

        return redirect()->route('projects.show', $project)->with('status', count($created).' photo(s) uploaded.');
    }

    public function updateMedia(Request $request, Project $project, MediaAsset $asset): RedirectResponse|JsonResponse
    {
        abort_unless($asset->project_id === $project->id, 404);

        $validated = $request->validate([
            'usage_role' => ['required', 'string', 'in:hero,gallery,logo,menu_scan,unused'],
            'caption' => ['nullable', 'string', 'max:180'],
            'alt_text' => ['nullable', 'string', 'max:180'],
        ]);

        if ($validated['usage_role'] === 'hero') {
            $project->mediaAssets()->where('usage_role', 'hero')->update(['usage_role' => 'gallery']);
        }

        $asset->update($validated);
        $this->syncGallerySectionFromMedia($project);

        if ($validated['usage_role'] === 'hero') {
            $hero = $project->sections()->where('section_key', 'hero')->first();
            if ($hero !== null) {
                $content = $hero->content;
                $content['hero_media_id'] = $asset->id;
                $content['hero_image_url'] = $asset->publicUrl();
                $hero->update(['content' => $content]);
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'asset' => $asset->fresh()]);
        }

        return redirect()->route('projects.show', $project)->with('status', 'Photo updated.');
    }

    public function deleteMedia(Request $request, Project $project, MediaAsset $asset): RedirectResponse|JsonResponse
    {
        abort_unless($asset->project_id === $project->id, 404);

        Storage::disk($asset->disk)->delete($asset->file_path);
        $assetId = $asset->id;
        $asset->delete();

        $hero = $project->sections()->where('section_key', 'hero')->first();
        if ($hero !== null && ($hero->content['hero_media_id'] ?? null) === $assetId) {
            $content = $hero->content;
            $content['hero_media_id'] = null;
            $content['hero_image_url'] = null;
            $hero->update(['content' => $content]);
        }

        $this->syncGallerySectionFromMedia($project);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('projects.show', $project)->with('status', 'Photo removed.');
    }

    private function syncGallerySectionFromMedia(Project $project): void
    {
        $gallery = $project->sections()->where('section_key', 'gallery')->first();
        if ($gallery === null) {
            return;
        }

        $photos = $project->mediaAssets()
            ->whereIn('usage_role', ['hero', 'gallery'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (MediaAsset $m) => [
                'media_asset_id' => $m->id,
                'url' => $m->publicUrl(),
                'caption' => $m->caption ?: '',
                'alt' => $m->alt_text ?: ($project->displayName().' photo'),
            ])
            ->values()
            ->all();

        $content = $gallery->content;
        $content['photos'] = $photos;
        $gallery->update([
            'content' => $content,
            'is_visible' => $photos !== [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $incoming
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    private function sanitizeSectionContent(string $sectionKey, array $incoming, array $existing, PromptInjectionGuard $guard): array
    {
        $cleanStr = fn (mixed $v): string => trim(strip_tags((string) ($v ?? '')));

        if ($sectionKey === 'hero') {
            $ctaHref = trim((string) ($incoming['cta_href'] ?? ($existing['cta_href'] ?? '#contact')));
            if (! str_starts_with($ctaHref, '#')) {
                $ctaHref = $guard->sanitizeSafeUrl($ctaHref) ?: '#contact';
            }

            return array_merge($existing, [
                'eyebrow' => $cleanStr($incoming['eyebrow'] ?? ''),
                'headline' => $cleanStr($incoming['headline'] ?? ($existing['headline'] ?? '')),
                'subheadline' => $cleanStr($incoming['subheadline'] ?? ''),
                'cta_label' => $cleanStr($incoming['cta_label'] ?? ''),
                'cta_href' => $ctaHref,
                'hero_media_id' => isset($incoming['hero_media_id']) && is_numeric($incoming['hero_media_id']) ? (int) $incoming['hero_media_id'] : ($existing['hero_media_id'] ?? null),
                'hero_image_url' => $incoming['hero_image_url'] ?? ($existing['hero_image_url'] ?? null),
            ]);
        }

        if ($sectionKey === 'about') {
            $paragraphs = [];
            foreach ((array) ($incoming['paragraphs'] ?? []) as $p) {
                $clean = $cleanStr($p);
                if ($clean !== '') {
                    $paragraphs[] = $clean;
                }
            }
            $highlights = [];
            foreach ((array) ($incoming['highlights'] ?? []) as $h) {
                $clean = $cleanStr($h);
                if ($clean !== '') {
                    $highlights[] = $clean;
                }
            }

            return [
                'heading' => $cleanStr($incoming['heading'] ?? 'About'),
                'paragraphs' => $paragraphs,
                'highlights' => $highlights,
            ];
        }

        if ($sectionKey === 'services') {
            $items = [];
            foreach ((array) ($incoming['items'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $name = $cleanStr($item['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $items[] = [
                    'category' => $cleanStr($item['category'] ?? 'General') ?: 'General',
                    'name' => $name,
                    'price' => $cleanStr($item['price'] ?? ''),
                    'description' => $cleanStr($item['description'] ?? ''),
                ];
            }

            return [
                'heading' => $cleanStr($incoming['heading'] ?? 'Services & Pricing'),
                'intro' => $cleanStr($incoming['intro'] ?? ''),
                'items' => $items,
            ];
        }

        if ($sectionKey === 'gallery') {
            $photos = [];
            foreach ((array) ($incoming['photos'] ?? ($existing['photos'] ?? [])) as $p) {
                if (! is_array($p) || empty($p['url'])) {
                    continue;
                }
                $photos[] = [
                    'media_asset_id' => $p['media_asset_id'] ?? null,
                    'url' => (string) $p['url'],
                    'caption' => $cleanStr($p['caption'] ?? ''),
                    'alt' => $cleanStr($p['alt'] ?? ''),
                ];
            }

            return [
                'heading' => $cleanStr($incoming['heading'] ?? 'Gallery'),
                'intro' => $cleanStr($incoming['intro'] ?? ''),
                'photos' => $photos,
            ];
        }

        if ($sectionKey === 'contact') {
            return [
                'heading' => $cleanStr($incoming['heading'] ?? 'Visit & Contact'),
                'phone' => $cleanStr($incoming['phone'] ?? ''),
                'email' => $cleanStr($incoming['email'] ?? ''),
                'address' => $cleanStr($incoming['address'] ?? ''),
                'city' => $cleanStr($incoming['city'] ?? ''),
                'hours' => $cleanStr($incoming['hours'] ?? ''),
                'google_maps_url' => $guard->sanitizeSafeUrl($incoming['google_maps_url'] ?? null) ?? '',
                'external_website' => $guard->sanitizeSafeUrl($incoming['external_website'] ?? null) ?? '',
            ];
        }

        if ($sectionKey === 'footer') {
            $socials = [];
            foreach ((array) ($incoming['social_links'] ?? []) as $link) {
                if (! is_array($link)) {
                    continue;
                }
                $safeUrl = $guard->sanitizeSafeUrl($link['url'] ?? null);
                if ($safeUrl === null) {
                    continue;
                }
                $socials[] = [
                    'platform' => $cleanStr($link['platform'] ?? 'website') ?: 'website',
                    'url' => $safeUrl,
                    'handle' => $cleanStr($link['handle'] ?? ''),
                ];
            }

            return [
                'business_name' => $cleanStr($incoming['business_name'] ?? ($existing['business_name'] ?? '')),
                'tagline' => $cleanStr($incoming['tagline'] ?? ''),
                'social_links' => $socials,
                'google_maps_url' => $guard->sanitizeSafeUrl($incoming['google_maps_url'] ?? null) ?? '',
            ];
        }

        return $existing;
    }
}
