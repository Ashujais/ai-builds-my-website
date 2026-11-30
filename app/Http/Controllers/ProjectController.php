<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Models\Clarification;
use App\Models\Project;
use App\Services\Builder\WebsiteGeneratorService;
use App\Services\Ingestion\IngestionPipelineService;
use App\Services\Reconciliation\FactReconciliationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class ProjectController extends Controller
{
    public function index(): View
    {
        $projects = Project::query()
            ->withCount([
                'sources',
                'mediaAssets',
                'clarifications as open_clarifications_count' => fn ($q) => $q->where('status', 'open'),
            ])
            ->latest('updated_at')
            ->get();

        return view('projects.index', [
            'projects' => $projects,
            'aiConfigured' => trim((string) config('services.gemini.api_key', '')) !== '',
            'geminiModel' => config('services.gemini.model', 'gemini-2.5-flash'),
        ]);
    }

    public function store(StoreProjectRequest $request, IngestionPipelineService $pipeline): RedirectResponse
    {
        $businessName = trim((string) $request->input('business_name', ''));
        $city = trim((string) $request->input('city', ''));
        $socialLinks = $request->parsedSocialLinks();

        $slugSeed = $businessName !== ''
            ? trim($businessName.($city !== '' ? " {$city}" : ''))
            : ($this->deriveSeedFromInputs($request, $socialLinks) ?: 'business-site');

        $project = Project::create([
            'business_name' => $businessName !== '' ? $businessName : null,
            'city' => $city !== '' ? $city : null,
            'slug' => Project::generateUniqueSlug($slugSeed),
            'status' => 'ingesting',
            'search_web' => $request->boolean('search_web', true),
        ]);

        $pipeline->ingestAndBuild($project, [
            'business_name' => $businessName,
            'city' => $city,
            'notes' => $request->input('notes'),
            'google_business_url' => $request->input('google_business_url'),
            'social_links' => $socialLinks,
            'documents' => $request->file('documents', []),
            'price_lists' => $request->file('price_lists', []),
            'photos' => $request->file('photos', []),
        ]);

        $message = $project->fresh()->hasBlockingClarifications()
            ? 'Sources analyzed! Please resolve the highlighted question(s) below so we never guess or invent facts.'
            : 'Website draft built from your verified sources!';

        return redirect()
            ->route('projects.show', $project)
            ->with('status', $message);
    }

    public function show(Project $project): View
    {
        $project->load([
            'sources',
            'facts',
            'clarifications',
            'mediaAssets',
            'sections.revisions',
            'generationLogs',
        ]);

        $securityAlerts = [];
        foreach ($project->sources as $source) {
            if (! empty($source->security_flags)) {
                foreach ($source->security_flags as $flag) {
                    $securityAlerts[] = array_merge($flag, ['source_label' => $source->label]);
                }
            }
        }

        $blockedSources = $project->sources->filter(fn ($s) => $s->isBlocked())->values();

        return view('projects.show', [
            'project' => $project,
            'themes' => config('builder.themes', []),
            'securityAlerts' => $securityAlerts,
            'blockedSources' => $blockedSources,
            'aiConfigured' => trim((string) config('services.gemini.api_key', '')) !== '',
            'geminiModel' => config('services.gemini.model', 'gemini-2.5-flash'),
        ]);
    }

    public function addSources(Request $request, Project $project, IngestionPipelineService $pipeline): RedirectResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:10000'],
            'google_business_url' => ['nullable', 'url', 'max:600'],
            'social_links_text' => ['nullable', 'string', 'max:5000'],
            'documents' => ['nullable', 'array', 'max:10'],
            'documents.*' => ['file', 'mimes:pdf,txt,md', 'max:15360'],
            'price_lists' => ['nullable', 'array', 'max:10'],
            'price_lists.*' => ['file', 'mimes:csv,tsv,txt,md,json,xlsx,pdf,jpg,jpeg,png,webp', 'max:15360'],
            'photos' => ['nullable', 'array', 'max:20'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp,gif', 'max:15360'],
        ]);

        $links = [];
        $text = trim((string) ($validated['social_links_text'] ?? ''));
        if ($text !== '') {
            foreach (preg_split('/[\r\n,]+/', $text) ?: [] as $line) {
                $trimmed = trim($line);
                if ($trimmed !== '' && filter_var($trimmed, FILTER_VALIDATE_URL) !== false) {
                    $links[] = $trimmed;
                }
            }
        }

        $pipeline->ingestAndBuild($project, [
            'notes' => $validated['notes'] ?? null,
            'google_business_url' => $validated['google_business_url'] ?? null,
            'social_links' => array_values(array_unique($links)),
            'documents' => $request->file('documents', []),
            'price_lists' => $request->file('price_lists', []),
            'photos' => $request->file('photos', []),
        ]);

        return redirect()
            ->route('projects.show', $project)
            ->with('status', 'Additional sources ingested and reconciled.');
    }

    public function resolveClarification(
        Request $request,
        Project $project,
        Clarification $clarification,
        FactReconciliationService $reconciler,
        WebsiteGeneratorService $generator
    ): RedirectResponse|JsonResponse {
        abort_unless($clarification->project_id === $project->id, 404);

        $validated = $request->validate([
            'choice' => ['required', 'string', 'max:500'],
            'custom_value' => ['nullable', 'string', 'max:500'],
        ]);

        $reconciler->resolveClarification($project, $clarification, $validated);
        $project->refresh();

        $generationMessage = null;
        if (! $project->hasBlockingClarifications() && ($clarification->type === 'business_disambiguation' || $clarification->type === 'fact_conflict' || $project->sections()->count() === 0)) {
            $genResult = $generator->generateFullWebsite($project);
            $generationMessage = $genResult['mode'] === 'gemini'
                ? 'Fact confirmed and website updated with AI!'
                : 'Fact confirmed and website updated using verified fallback builder.';
        } elseif ($clarification->type === 'missing_fact') {
            $generator->generateFullWebsite($project);
            $generationMessage = 'Saved your update and refreshed website sections.';
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $generationMessage ?: 'Clarification saved.',
                'has_blocking' => $project->hasBlockingClarifications(),
            ]);
        }

        return redirect()
            ->route('projects.show', $project)
            ->with('status', $generationMessage ?: 'Clarification saved.');
    }

    public function regenerateAll(Request $request, Project $project, WebsiteGeneratorService $generator): RedirectResponse|JsonResponse
    {
        if ($project->hasBlockingClarifications()) {
            $error = 'Please resolve open business identity or source conflict questions before regenerating.';
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $error], 422);
            }

            return redirect()->route('projects.show', $project)->with('error', $error);
        }

        $result = $generator->generateFullWebsite($project);
        $message = $result['mode'] === 'gemini'
            ? 'Full website regenerated with Gemini AI using your verified facts.'
            : 'AI service unavailable ('.$result['error'].'). Rebuilt cleanly using verified template fallback.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'mode' => $result['mode'],
                'error' => $result['error'],
                'message' => $message,
            ]);
        }

        return redirect()->route('projects.show', $project)->with(
            $result['mode'] === 'gemini' ? 'status' : 'warning',
            $message
        );
    }

    public function updateTheme(Request $request, Project $project): RedirectResponse|JsonResponse
    {
        $themes = config('builder.themes', []);
        $validated = $request->validate([
            'theme_key' => ['required', 'string', 'in:'.implode(',', array_keys($themes))],
            'slug' => ['nullable', 'string', 'max:70'],
            'accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ]);

        $themeConfig = $themes[$validated['theme_key']];
        if (! empty($validated['accent_color'])) {
            $themeConfig['accent'] = $validated['accent_color'];
        }

        $newSlug = ! empty($validated['slug'])
            ? Project::generateUniqueSlug($validated['slug'], $project->id)
            : $project->slug;

        $project->update([
            'theme_key' => $validated['theme_key'],
            'theme_config' => $themeConfig,
            'slug' => $newSlug,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'slug' => $project->slug,
                'theme_key' => $project->theme_key,
                'theme_config' => $project->theme_config,
            ]);
        }

        return redirect()->route('projects.show', $project)->with('status', 'Theme and public URL settings updated.');
    }

    public function publish(Request $request, Project $project): RedirectResponse|JsonResponse
    {
        if ($project->hasBlockingClarifications()) {
            $msg = 'Cannot publish yet: please resolve open business disambiguation or conflicting source facts first.';
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return redirect()->route('projects.show', $project)->with('error', $msg);
        }

        $sections = $project->sections()
            ->where('is_visible', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn ($s) => [
                'section_key' => $s->section_key,
                'title' => $s->title,
                'content' => $s->content,
            ])
            ->values()
            ->all();

        $snapshot = [
            'business_name' => $project->displayName(),
            'city' => $project->city,
            'theme_key' => $project->theme_key,
            'theme_config' => $project->theme_config,
            'verified_profile' => $project->verified_profile,
            'sections' => $sections,
            'published_at' => now()->toIso8601String(),
        ];

        $project->update([
            'status' => 'published',
            'published_snapshot' => $snapshot,
            'published_at' => now(),
        ]);

        $publicUrl = route('public.site.show', ['slug' => $project->slug]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'public_url' => $publicUrl,
                'published_at' => $project->published_at?->toIso8601String(),
            ]);
        }

        return redirect()
            ->route('projects.show', $project)
            ->with('status', "Published! Your live site is ready at {$publicUrl}");
    }

    public function unpublish(Project $project): RedirectResponse
    {
        $project->update([
            'status' => 'draft',
        ]);

        return redirect()
            ->route('projects.show', $project)
            ->with('status', 'Site unpublished. Public URL is now offline while your draft remains editable.');
    }

    public function destroy(Project $project): RedirectResponse
    {
        Storage::disk('public')->deleteDirectory("projects/{$project->id}");
        Storage::disk('local')->deleteDirectory("projects/{$project->id}");
        $project->delete();

        return redirect()->route('projects.index')->with('status', 'Project deleted.');
    }

    /**
     * @param  array<int, string>  $socialLinks
     */
    private function deriveSeedFromInputs(StoreProjectRequest $request, array $socialLinks): ?string
    {
        if ($request->hasFile('documents')) {
            $first = $request->file('documents')[0];

            return pathinfo($first->getClientOriginalName(), PATHINFO_FILENAME);
        }
        if ($request->hasFile('price_lists')) {
            $first = $request->file('price_lists')[0];

            return pathinfo($first->getClientOriginalName(), PATHINFO_FILENAME);
        }
        if ($socialLinks !== []) {
            $path = trim((string) parse_url($socialLinks[0], PHP_URL_PATH), '/');

            return $path !== '' ? str_replace('/', '-', $path) : (string) parse_url($socialLinks[0], PHP_URL_HOST);
        }

        return null;
    }
}
