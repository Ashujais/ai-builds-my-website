<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\View\View;

class PublicSiteController extends Controller
{
    public function preview(Project $project): View
    {
        $project->load(['sections']);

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

        return view('public.site', [
            'project' => $project,
            'isPreview' => true,
            'site' => [
                'business_name' => $project->displayName(),
                'city' => $project->city,
                'theme_key' => $project->theme_key,
                'theme_config' => $project->theme_config ?: config('builder.themes.editorial_warm'),
                'sections' => $sections,
            ],
        ]);
    }

    public function show(string $slug): View
    {
        $project = Project::query()
            ->where('slug', $slug)
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->firstOrFail();

        $snapshot = is_array($project->published_snapshot) ? $project->published_snapshot : [];
        if ($snapshot === []) {
            abort(404);
        }

        return view('public.site', [
            'project' => $project,
            'isPreview' => false,
            'site' => $snapshot,
        ]);
    }
}
