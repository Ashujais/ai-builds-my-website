@extends('layouts.studio')

@section('title', $project->displayName().' — SiteForge AI Studio')

@section('header-actions')
    <div class="flex flex-wrap lg:flex-nowrap items-center justify-end gap-1.5 sm:gap-2">
        <a href="{{ route('projects.index') }}" class="whitespace-nowrap rounded-lg border border-stone-200 px-2.5 py-1.5 text-xs font-medium text-stone-700 hover:bg-stone-100">
            &larr; All Sites
        </a>
        <a href="{{ route('projects.preview', $project) }}" target="_blank" class="whitespace-nowrap rounded-lg border border-stone-200 px-2.5 py-1.5 text-xs font-medium text-stone-700 hover:bg-stone-100">
            Preview &nearr;
        </a>
        @if ($project->isPublished())
            <a href="{{ route('public.site.show', ['slug' => $project->slug]) }}" target="_blank"
                class="max-w-[170px] truncate whitespace-nowrap rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100"
                title="/s/{{ $project->slug }}">
                Live: /s/{{ $project->slug }} &nearr;
            </a>
        @endif
        <form action="{{ route('projects.regenerate', $project) }}" method="POST" class="inline">
            @csrf
            <button type="submit"
                class="whitespace-nowrap rounded-lg border border-stone-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-stone-800 hover:bg-stone-100">
                Regenerate
            </button>
        </form>
        <form action="{{ route('projects.publish', $project) }}" method="POST" class="inline">
            @csrf
            <button type="submit"
                class="whitespace-nowrap rounded-lg bg-stone-900 px-3 py-1.5 text-xs font-semibold text-white shadow-sm hover:bg-stone-800">
                {{ $project->isPublished() ? 'Publish Updates' : 'Publish Website' }}
            </button>
        </form>
    </div>
@endsection

@section('content')
@php
    $openClarifications = $project->clarifications->where('status', 'open');
    $openBlockingCount = $openClarifications->whereIn('type', ['business_disambiguation', 'fact_conflict'])->count();
    $defaultTab = $openBlockingCount > 0 || $project->sections->isEmpty() ? 'clarify' : 'editor';
@endphp

<div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8"
    x-data="{
        tab: '{{ $defaultTab }}',
        previewDevice: 'desktop',
        previewTick: Date.now(),
        toast: null,
        toastType: 'success',
        showToast(msg, type = 'success') {
            this.toast = msg;
            this.toastType = type;
            setTimeout(() => { if (this.toast === msg) this.toast = null; }, 5000);
        },
        refreshPreview() {
            this.previewTick = Date.now();
        }
    }">

    {{-- Inline Toast --}}
    <div x-show="toast" x-cloak x-transition
        class="fixed bottom-5 right-5 z-50 max-w-md rounded-xl px-4 py-3 text-sm font-medium shadow-lg ring-1"
        :class="toastType === 'error' ? 'bg-rose-900 text-white ring-rose-700' : (toastType === 'warning' ? 'bg-amber-900 text-white ring-amber-700' : 'bg-stone-900 text-white ring-stone-700')">
        <span x-text="toast"></span>
    </div>

    {{-- Project Header Summary --}}
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-stone-200 bg-white p-5 shadow-xs">
        <div>
            <div class="flex flex-wrap items-center gap-2.5">
                <h1 class="text-2xl font-semibold tracking-tight text-stone-900">{{ $project->displayName() }}</h1>
                <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold
                    {{ $project->status === 'published' ? 'bg-emerald-100 text-emerald-800' : ($project->status === 'needs_clarification' ? 'bg-amber-100 text-amber-800' : 'bg-stone-100 text-stone-700') }}">
                    {{ str_replace('_', ' ', ucfirst($project->status)) }}
                </span>
                @if ($project->generation_mode)
                    <span class="rounded-full bg-indigo-50 px-2.5 py-0.5 text-xs font-medium text-indigo-700 ring-1 ring-indigo-200">
                        {{ $project->generation_mode === 'gemini' ? 'Built with Gemini AI' : 'Built with Grounded Fallback' }}
                    </span>
                @endif
            </div>
            <p class="mt-1 text-xs text-stone-500">
                {{ $project->city ? $project->city.' · ' : '' }}
                Public URL: <code class="rounded bg-stone-100 px-1.5 py-0.5 text-stone-800">{{ url('/s/'.$project->slug) }}</code>
                @if ($project->isPublished())
                    <span class="ml-2 text-emerald-700 font-medium">· Published {{ $project->published_at?->diffForHumans() }}</span>
                @else
                    <span class="ml-2 text-stone-500">· Draft (not live yet)</span>
                @endif
            </p>
        </div>

        <div class="flex items-center gap-2">
            @if ($project->isPublished())
                <form action="{{ route('projects.unpublish', $project) }}" method="POST">
                    @csrf
                    <button type="submit" class="rounded-lg border border-stone-300 px-3 py-1.5 text-xs font-medium text-stone-700 hover:bg-stone-100">
                        Unpublish
                    </button>
                </form>
            @endif
            <form action="{{ route('projects.destroy', $project) }}" method="POST" onsubmit="return confirm('Delete this website project and uploaded files?')">
                @csrf
                @method('DELETE')
                <button type="submit" class="rounded-lg border border-rose-200 px-3 py-1.5 text-xs font-medium text-rose-700 hover:bg-rose-50">
                    Delete
                </button>
            </form>
        </div>
    </div>

    {{-- Edge Case Alert Strip --}}
    <div class="space-y-3 mb-6">
        @if ($securityAlerts !== [])
            <div class="rounded-2xl border border-rose-300 bg-rose-50 p-4 text-sm text-rose-950">
                <div class="flex items-start gap-3">
                    <span class="mt-0.5 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-rose-600 text-xs font-bold text-white">!</span>
                    <div class="flex-1">
                        <p class="font-semibold">Security Guard neutralized {{ count($securityAlerts) }} suspicious hidden instruction(s) in submitted sources</p>
                        <p class="mt-0.5 text-xs text-rose-800">Embedded prompt injections / script payloads were stripped before reaching AI or the website.</p>
                        <ul class="mt-2 space-y-1 text-xs text-rose-900">
                            @foreach (array_slice($securityAlerts, 0, 5) as $alert)
                                <li>
                                    <span class="font-semibold">[{{ $alert['source_label'] ?? 'Source' }}]</span>
                                    {{ $alert['message'] ?? $alert['pattern'] }}
                                    @if (!empty($alert['excerpt']))
                                        <code class="ml-1 rounded bg-rose-100 px-1.5 py-0.5 text-[11px]">{{ $alert['excerpt'] }}</code>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </div>
        @endif

        @if ($blockedSources->isNotEmpty())
            <div class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
                <p class="font-semibold">Some social or listing sites blocked automated scraping ({{ $blockedSources->count() }}):</p>
                <ul class="mt-1.5 space-y-1 text-xs text-amber-900">
                    @foreach ($blockedSources as $blocked)
                        <li><span class="font-semibold">{{ $blocked->label }}:</span> {{ $blocked->status_message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (!empty($project->last_ai_error))
            <div class="rounded-2xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-950 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p class="font-semibold">AI Fallback Mode Active — Site Remains Fully Editable</p>
                    <p class="text-xs text-indigo-800 mt-0.5">{{ $project->last_ai_error }}</p>
                </div>
                <form action="{{ route('projects.regenerate', $project) }}" method="POST">
                    @csrf
                    <button type="submit" class="rounded-lg bg-indigo-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-indigo-600">
                        Retry AI Build
                    </button>
                </form>
            </div>
        @endif
    </div>

    {{-- Studio Navigation Tabs --}}
    <div class="mb-6 flex flex-wrap sm:flex-nowrap gap-2 border-b border-stone-200 pb-3 overflow-x-auto">
        <button type="button" @click="tab = 'clarify'"
            class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-xl px-3 py-2 text-xs sm:text-sm font-semibold transition"
            :class="tab === 'clarify' ? 'bg-stone-900 text-white' : 'bg-white text-stone-700 border border-stone-200 hover:bg-stone-100'">
            <span>1. Verify Facts</span>
            @if ($openClarifications->where('type', '!=', 'source_blocked')->count() > 0)
                <span class="rounded-full px-2 py-0.5 text-xs font-bold {{ $openBlockingCount > 0 ? 'bg-amber-400 text-stone-950' : 'bg-stone-200 text-stone-800' }}">
                    {{ $openClarifications->where('type', '!=', 'source_blocked')->count() }}
                </span>
            @endif
        </button>

        <button type="button" @click="tab = 'editor'"
            class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-xl px-3 py-2 text-xs sm:text-sm font-semibold transition"
            :class="tab === 'editor' ? 'bg-stone-900 text-white' : 'bg-white text-stone-700 border border-stone-200 hover:bg-stone-100'">
            <span>2. Editor &amp; Preview</span>
            <span class="rounded-full bg-stone-200/80 px-2 py-0.5 text-xs text-stone-800">{{ $project->sections->count() }}</span>
        </button>

        <button type="button" @click="tab = 'sources'"
            class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-xl px-3 py-2 text-xs sm:text-sm font-semibold transition"
            :class="tab === 'sources' ? 'bg-stone-900 text-white' : 'bg-white text-stone-700 border border-stone-200 hover:bg-stone-100'">
            <span>3. Sources &amp; Logs</span>
            <span class="rounded-full bg-stone-200/80 px-2 py-0.5 text-xs text-stone-800">{{ $project->sources->count() }}</span>
        </button>
    </div>

    {{-- TAB 1: VERIFY & CLARIFY --}}
    <div x-show="tab === 'clarify'" x-cloak class="space-y-6">
        @php
            $actionableClarifications = $openClarifications->where('type', '!=', 'source_blocked');
        @endphp

        @if ($actionableClarifications->isEmpty())
            <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5 text-sm text-emerald-900 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <p class="font-semibold">All business facts are verified and conflict-free!</p>
                    <p class="text-xs text-emerald-800 mt-0.5">Head to the Website Editor tab to customize sections, regenerate copy, or publish.</p>
                </div>
                <button type="button" @click="tab = 'editor'" class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-600">
                    Open Website Editor &rarr;
                </button>
            </div>
        @else
            <div class="space-y-4">
                @foreach ($actionableClarifications as $clarification)
                    <div class="rounded-2xl border p-6 shadow-xs {{ in_array($clarification->type, ['business_disambiguation', 'fact_conflict'], true) ? 'border-amber-300 bg-amber-50/70' : 'border-stone-200 bg-white' }}">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <span class="inline-block rounded-full px-2.5 py-0.5 text-[11px] font-bold uppercase tracking-wider
                                    {{ $clarification->type === 'business_disambiguation' ? 'bg-amber-200 text-amber-950' : ($clarification->type === 'fact_conflict' ? 'bg-rose-100 text-rose-800' : 'bg-stone-100 text-stone-700') }}">
                                    {{ str_replace('_', ' ', $clarification->type) }}
                                </span>
                                <h2 class="mt-2 text-lg font-semibold text-stone-900">{{ $clarification->question }}</h2>
                                @if ($clarification->helper_text)
                                    <p class="mt-1 text-sm text-stone-600">{{ $clarification->helper_text }}</p>
                                @endif
                            </div>
                        </div>

                        <form action="{{ route('projects.clarifications.resolve', [$project, $clarification]) }}" method="POST" class="mt-4 space-y-3"
                            x-data="{ choice: '{{ $clarification->type === 'missing_fact' ? '__custom__' : '' }}', customValue: '' }">
                            @csrf

                            @if ($clarification->type === 'business_disambiguation')
                                <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                                    @foreach ($clarification->options ?? [] as $opt)
                                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 bg-white p-4 transition hover:border-amber-500">
                                            <input type="radio" name="choice" value="{{ $opt['candidate_id'] }}" x-model="choice" required class="mt-1 text-amber-600 focus:ring-amber-500">
                                            <div class="text-xs space-y-1">
                                                <p class="text-sm font-semibold text-stone-900">{{ $opt['name'] ?? 'Business Candidate' }}</p>
                                                @if (!empty($opt['category']))
                                                    <p class="text-amber-800 font-medium">{{ $opt['category'] }}</p>
                                                @endif
                                                @if (!empty($opt['address']))
                                                    <p class="text-stone-700">Address: {{ $opt['address'] }}</p>
                                                @endif
                                                @if (!empty($opt['phone']))
                                                    <p class="text-stone-700">Phone: {{ $opt['phone'] }}</p>
                                                @endif
                                                @if (!empty($opt['website']))
                                                    <p class="text-stone-600 break-all">Site: {{ $opt['website'] }}</p>
                                                @endif
                                                @if (!empty($opt['snippet']))
                                                    <p class="text-stone-500 line-clamp-2">{{ $opt['snippet'] }}</p>
                                                @endif
                                                <p class="text-[11px] text-stone-400">Source: {{ $opt['source_label'] ?? 'Web' }}</p>
                                            </div>
                                        </label>
                                    @endforeach
                                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-dashed border-stone-300 bg-white p-4 transition hover:border-stone-500">
                                        <input type="radio" name="choice" value="none" x-model="choice" required class="mt-1 text-amber-600 focus:ring-amber-500">
                                        <div class="text-xs">
                                            <p class="text-sm font-semibold text-stone-900">None of these is my business</p>
                                            <p class="text-stone-500 mt-0.5">Discard search listings and build strictly from my uploaded files, links, and notes.</p>
                                        </div>
                                    </label>
                                </div>
                                <button type="submit" class="rounded-xl bg-stone-900 px-5 py-2.5 text-xs font-semibold text-white hover:bg-stone-800">
                                    Confirm Selected Business &amp; Build Site
                                </button>
                            @elseif ($clarification->type === 'fact_conflict')
                                <div class="space-y-2.5">
                                    @foreach ($clarification->options ?? [] as $opt)
                                        <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 bg-white p-4 transition hover:border-amber-500">
                                            <input type="radio" name="choice" value="{{ $opt['value'] }}" x-model="choice" required class="mt-1 text-amber-600 focus:ring-amber-500">
                                            <div class="text-xs space-y-1">
                                                <p class="text-sm font-semibold text-stone-900">{{ $opt['value'] }}</p>
                                                <p class="text-stone-600">
                                                    Reported by: <span class="font-medium">{{ implode(', ', $opt['sources'] ?? []) }}</span>
                                                </p>
                                                @if (!empty($opt['quotes']))
                                                    <p class="text-stone-500 italic">"{{ implode('" · "', array_slice($opt['quotes'], 0, 2)) }}"</p>
                                                @endif
                                            </div>
                                        </label>
                                    @endforeach

                                    <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 bg-white p-4">
                                        <input type="radio" name="choice" value="__custom__" x-model="choice" required class="mt-1 text-amber-600 focus:ring-amber-500">
                                        <div class="flex-1 text-xs">
                                            <p class="text-sm font-semibold text-stone-900">Enter the correct value manually</p>
                                            <input type="text" name="custom_value" x-model="customValue" :disabled="choice !== '__custom__'"
                                                placeholder="Enter verified {{ $clarification->fact_key }}"
                                                class="mt-2 w-full rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-amber-600 focus:outline-none disabled:bg-stone-100">
                                        </div>
                                    </label>
                                </div>

                                <div class="flex flex-wrap gap-2 pt-1">
                                    <button type="submit" class="rounded-xl bg-stone-900 px-5 py-2.5 text-xs font-semibold text-white hover:bg-stone-800">
                                        Confirm Truth &amp; Update Website
                                    </button>
                                    <button type="submit" name="choice" value="__omit__" formnovalidate
                                        class="rounded-xl border border-stone-300 bg-white px-4 py-2.5 text-xs font-medium text-stone-700 hover:bg-stone-100">
                                        Omit from Website
                                    </button>
                                </div>
                            @else
                                <div class="flex flex-wrap items-center gap-2">
                                    <input type="hidden" name="choice" value="__custom__">
                                    <input type="text" name="custom_value" x-model="customValue"
                                        placeholder="Enter verified {{ $clarification->fact_key }}..."
                                        class="flex-1 min-w-[240px] rounded-xl border border-stone-300 px-3.5 py-2 text-sm focus:border-amber-600 focus:outline-none">
                                    <button type="submit" class="rounded-xl bg-stone-900 px-4 py-2 text-xs font-semibold text-white hover:bg-stone-800">
                                        Save &amp; Add to Site
                                    </button>
                                    <button type="submit" name="choice" value="__omit__"
                                        class="rounded-xl border border-stone-300 bg-white px-4 py-2 text-xs font-medium text-stone-700 hover:bg-stone-100">
                                        Skip / Leave Hidden
                                    </button>
                                </div>
                            @endif
                        </form>
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Verified Facts Ledger --}}
        <div class="rounded-2xl border border-stone-200 bg-white p-6 shadow-xs">
            <h3 class="text-base font-semibold text-stone-900">Verified Facts Ledger (Saved in MySQL)</h3>
            <p class="mt-1 text-xs text-stone-500">Every factual claim below links directly to its uploaded file, scraped link, or owner confirmation.</p>

            @if ($project->facts->isEmpty())
                <p class="mt-4 text-sm text-stone-500">No facts extracted yet.</p>
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full divide-y divide-stone-200 text-left text-xs">
                        <thead class="bg-stone-50 text-stone-600">
                            <tr>
                                <th class="px-3 py-2.5 font-semibold">Field</th>
                                <th class="px-3 py-2.5 font-semibold">Value</th>
                                <th class="px-3 py-2.5 font-semibold">Source Provenance</th>
                                <th class="px-3 py-2.5 font-semibold">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100">
                            @foreach ($project->facts as $fact)
                                <tr>
                                    <td class="px-3 py-2.5 font-medium text-stone-800">{{ $fact->fact_key }}</td>
                                    <td class="px-3 py-2.5 text-stone-700 max-w-md">{{ Str::limit($fact->fact_value, 140) }}</td>
                                    <td class="px-3 py-2.5 text-stone-500">{{ $fact->source_label }}</td>
                                    <td class="px-3 py-2.5">
                                        <span class="rounded-full px-2 py-0.5 text-[11px] font-medium
                                            {{ $fact->status === 'user_confirmed' ? 'bg-emerald-100 text-emerald-800' : ($fact->status === 'conflicted' ? 'bg-rose-100 text-rose-800' : ($fact->status === 'rejected' ? 'bg-stone-100 text-stone-400 line-through' : 'bg-blue-50 text-blue-700')) }}">
                                            {{ str_replace('_', ' ', $fact->status) }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    {{-- TAB 2: WEBSITE EDITOR & LIVE PREVIEW --}}
    <div x-show="tab === 'editor'" x-cloak class="space-y-6">
        @if ($project->sections->isEmpty())
            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-6 text-sm text-amber-900">
                <p class="font-semibold">Website generation is paused until open questions are resolved.</p>
                <p class="mt-1 text-xs">Please confirm the correct business or resolve conflicting facts in Tab 1 ("Verify &amp; Clarify Facts"), and your website sections will be built automatically.</p>
            </div>
        @else
            {{-- Theme & Slug Bar --}}
            <form action="{{ route('projects.theme.update', $project) }}" method="POST"
                class="rounded-2xl border border-stone-200 bg-white p-4 shadow-xs flex flex-wrap items-end justify-between gap-4">
                @csrf
                @method('PATCH')

                <div class="flex flex-wrap items-end gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-stone-700">Visual Theme</label>
                        <select name="theme_key" class="mt-1 rounded-xl border border-stone-300 px-3 py-2 text-xs font-medium text-stone-800 focus:border-amber-600 focus:outline-none">
                            @foreach ($themes as $key => $cfg)
                                <option value="{{ $key }}" @selected($project->theme_key === $key)>{{ $cfg['name'] }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-stone-700">Accent Color</label>
                        <input type="color" name="accent_color" value="{{ $project->theme_config['accent'] ?? '#c2410c' }}"
                            class="mt-1 h-9 w-14 cursor-pointer rounded-lg border border-stone-300 p-0.5">
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-stone-700">Public URL Slug (/s/...)</label>
                        <input type="text" name="slug" value="{{ $project->slug }}"
                            class="mt-1 rounded-xl border border-stone-300 px-3 py-2 text-xs text-stone-800 focus:border-amber-600 focus:outline-none">
                    </div>
                </div>

                <button type="submit" class="rounded-xl bg-stone-900 px-4 py-2 text-xs font-semibold text-white hover:bg-stone-800">
                    Save Theme &amp; URL
                </button>
            </form>

            {{-- Split Pane: Sections Editor + Sticky Preview --}}
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 items-start">
                {{-- Left: Section Editors --}}
                <div class="lg:col-span-6 min-w-0 space-y-4">
                    @foreach ($project->sections as $idx => $section)
                        @php
                            $c = $section->content ?? [];
                        @endphp
                        <div class="rounded-2xl border border-stone-200 bg-white p-5 shadow-xs"
                            x-data="{
                                openEdit: {{ $idx === 0 ? 'true' : 'false' }},
                                openAi: false,
                                openHistory: false,
                                aiInstruction: '',
                                aiLoading: false,
                                aiError: null,
                                saving: false,
                                sectionTitle: @js($section->title),
                                isVisible: {{ $section->is_visible ? 'true' : 'false' }},
                                content: @js($c),
                                addService() {
                                    if (!Array.isArray(this.content.items)) this.content.items = [];
                                    this.content.items.push({ category: 'General', name: '', price: '', description: '' });
                                },
                                removeService(i) {
                                    this.content.items.splice(i, 1);
                                },
                                addParagraph() {
                                    if (!Array.isArray(this.content.paragraphs)) this.content.paragraphs = [];
                                    this.content.paragraphs.push('');
                                },
                                removeParagraph(i) {
                                    this.content.paragraphs.splice(i, 1);
                                },
                                addHighlight() {
                                    if (!Array.isArray(this.content.highlights)) this.content.highlights = [];
                                    this.content.highlights.push('');
                                },
                                removeHighlight(i) {
                                    this.content.highlights.splice(i, 1);
                                },
                                addSocial() {
                                    if (!Array.isArray(this.content.social_links)) this.content.social_links = [];
                                    this.content.social_links.push({ platform: 'instagram', url: '', handle: '' });
                                },
                                removeSocial(i) {
                                    this.content.social_links.splice(i, 1);
                                },
                                async saveSection() {
                                    this.saving = true;
                                    try {
                                        const res = await fetch('{{ route('projects.sections.update', [$project, $section]) }}', {
                                            method: 'PATCH',
                                            headers: {
                                                'Content-Type': 'application/json',
                                                'Accept': 'application/json',
                                                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
                                            },
                                            body: JSON.stringify({
                                                title: this.sectionTitle,
                                                is_visible: this.isVisible,
                                                content: this.content
                                            })
                                        });
                                        const data = await res.json();
                                        if (res.ok && data.ok) {
                                            showToast(data.message || 'Section saved.');
                                            refreshPreview();
                                        } else {
                                            showToast(data.message || 'Could not save section.', 'error');
                                        }
                                    } catch (e) {
                                        showToast('Network error saving section.', 'error');
                                    } finally {
                                        this.saving = false;
                                    }
                                },
                                async regenerateSection() {
                                    this.aiLoading = true;
                                    this.aiError = null;
                                    try {
                                        const res = await fetch('{{ route('projects.sections.regenerate', [$project, $section]) }}', {
                                            method: 'POST',
                                            headers: {
                                                'Content-Type': 'application/json',
                                                'Accept': 'application/json',
                                                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
                                            },
                                            body: JSON.stringify({ instruction: this.aiInstruction })
                                        });
                                        const data = await res.json();
                                        if (res.ok && data.ok) {
                                            this.content = data.section.content;
                                            this.openAi = false;
                                            this.aiInstruction = '';
                                            showToast('Section regenerated with Gemini AI!');
                                            refreshPreview();
                                        } else {
                                            this.aiError = data.error || 'AI service unavailable. Your existing content is preserved.';
                                            showToast(this.aiError, 'warning');
                                        }
                                    } catch (e) {
                                        this.aiError = 'Could not reach server for AI regeneration.';
                                    } finally {
                                        this.aiLoading = false;
                                    }
                                }
                            }">

                            {{-- Section Header Controls --}}
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <button type="button" @click="openEdit = !openEdit" class="flex items-center gap-2 text-left">
                                    <span class="text-sm font-semibold text-stone-900" x-text="sectionTitle"></span>
                                    <span class="rounded-full bg-stone-100 px-2 py-0.5 text-[11px] text-stone-600">
                                        v{{ $section->version }} · {{ $section->generation_mode }}
                                    </span>
                                    <span x-show="!isVisible" class="rounded-full bg-stone-200 px-2 py-0.5 text-[11px] font-medium text-stone-600">Hidden</span>
                                </button>

                                <div class="flex items-center gap-1.5">
                                    <label class="inline-flex items-center gap-1 text-xs text-stone-600 cursor-pointer mr-1">
                                        <input type="checkbox" x-model="isVisible" @change="saveSection()" class="rounded border-stone-300 text-amber-600">
                                        <span>Show</span>
                                    </label>
                                    <button type="button" @click="openAi = !openAi; openEdit = true"
                                        class="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-900 hover:bg-amber-100">
                                        AI Regenerate
                                    </button>
                                    @if ($section->revisions->count() > 1)
                                        <button type="button" @click="openHistory = !openHistory"
                                            class="rounded-lg border border-stone-200 px-2.5 py-1 text-xs text-stone-600 hover:bg-stone-100">
                                            History ({{ $section->revisions->count() }})
                                        </button>
                                    @endif
                                    <button type="button" @click="openEdit = !openEdit"
                                        class="rounded-lg border border-stone-200 px-2.5 py-1 text-xs text-stone-600 hover:bg-stone-100"
                                        x-text="openEdit ? 'Collapse' : 'Edit'"></button>
                                </div>
                            </div>

                            {{-- AI Regenerate Box --}}
                            <div x-show="openAi" x-cloak class="mt-3 rounded-xl border border-amber-200 bg-amber-50/80 p-3.5 space-y-2">
                                <label class="block text-xs font-semibold text-amber-950">Regenerate "{{ $section->title }}" with AI (strictly using verified facts)</label>
                                <div class="flex gap-2">
                                    <input type="text" x-model="aiInstruction" placeholder="Optional guidance (e.g. warmer tone, shorter headline)..."
                                        class="flex-1 rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs focus:border-amber-600 focus:outline-none">
                                    <button type="button" @click="regenerateSection()" :disabled="aiLoading"
                                        class="rounded-lg bg-amber-700 px-3.5 py-1.5 text-xs font-semibold text-white hover:bg-amber-600 disabled:opacity-60">
                                        <span x-text="aiLoading ? 'Generating...' : 'Regenerate'"></span>
                                    </button>
                                </div>
                                <p x-show="aiError" x-text="aiError" class="text-xs font-medium text-rose-700"></p>
                            </div>

                            {{-- Revision History Box --}}
                            @if ($section->revisions->count() > 1)
                                <div x-show="openHistory" x-cloak class="mt-3 rounded-xl border border-stone-200 bg-stone-50 p-3 text-xs space-y-2">
                                    <p class="font-semibold text-stone-700">Saved Revisions in MySQL:</p>
                                    @foreach ($section->revisions->take(5) as $rev)
                                        <div class="flex items-center justify-between gap-2">
                                            <span class="text-stone-600">v{{ $rev->version }} ({{ $rev->generation_mode }}) — {{ $rev->instruction ?: 'Saved' }}</span>
                                            <form action="{{ route('projects.sections.revert', [$project, $section, $rev]) }}" method="POST">
                                                @csrf
                                                <button type="submit" class="text-amber-700 font-semibold hover:underline">Restore</button>
                                            </form>
                                        </div>
                                    @endforeach
                                </div>
                            @endif

                            {{-- Structured Section Fields --}}
                            <div x-show="openEdit" x-cloak class="mt-4 border-t border-stone-100 pt-4 space-y-3 text-xs">
                                @if ($section->section_key === 'hero')
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div>
                                            <label class="font-medium text-stone-700">Eyebrow Badge</label>
                                            <input type="text" x-model="content.eyebrow" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">Hero Photo</label>
                                            <select class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs"
                                                @change="content.hero_image_url = $event.target.value || null">
                                                <option value="">No Hero Photo</option>
                                                @foreach ($project->mediaAssets->where('usage_role', '!=', 'menu_scan') as $asset)
                                                    <option value="{{ $asset->publicUrl() }}" @selected(($c['hero_image_url'] ?? '') === $asset->publicUrl())>
                                                        {{ $asset->original_name }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>
                                    <div>
                                        <label class="font-medium text-stone-700">Headline</label>
                                        <input type="text" x-model="content.headline" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-sm font-medium">
                                    </div>
                                    <div>
                                        <label class="font-medium text-stone-700">Subheadline</label>
                                        <textarea rows="2" x-model="content.subheadline" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs"></textarea>
                                    </div>
                                    <div class="grid grid-cols-2 gap-3">
                                        <div>
                                            <label class="font-medium text-stone-700">Primary CTA Label</label>
                                            <input type="text" x-model="content.cta_label" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">CTA Target (tel:, #contact, URL)</label>
                                            <input type="text" x-model="content.cta_href" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                    </div>
                                @elseif ($section->section_key === 'about')
                                    <div>
                                        <label class="font-medium text-stone-700">Section Heading</label>
                                        <input type="text" x-model="content.heading" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                    </div>
                                    <div class="space-y-2">
                                        <div class="flex items-center justify-between">
                                            <label class="font-medium text-stone-700">Paragraphs</label>
                                            <button type="button" @click="addParagraph()" class="text-amber-700 font-semibold">+ Add Paragraph</button>
                                        </div>
                                        <template x-for="(p, i) in (content.paragraphs || [])" :key="i">
                                            <div class="flex gap-2">
                                                <textarea rows="2" x-model="content.paragraphs[i]" class="flex-1 rounded-lg border border-stone-300 px-3 py-2 text-xs"></textarea>
                                                <button type="button" @click="removeParagraph(i)" class="self-start rounded border border-stone-200 px-2 py-1 text-stone-500 hover:bg-stone-100">&times;</button>
                                            </div>
                                        </template>
                                    </div>
                                    <div class="space-y-2">
                                        <div class="flex items-center justify-between">
                                            <label class="font-medium text-stone-700">Factual Highlights</label>
                                            <button type="button" @click="addHighlight()" class="text-amber-700 font-semibold">+ Add Highlight</button>
                                        </div>
                                        <template x-for="(h, i) in (content.highlights || [])" :key="i">
                                            <div class="flex gap-2">
                                                <input type="text" x-model="content.highlights[i]" class="flex-1 rounded-lg border border-stone-300 px-3 py-1.5 text-xs">
                                                <button type="button" @click="removeHighlight(i)" class="rounded border border-stone-200 px-2 py-1 text-stone-500 hover:bg-stone-100">&times;</button>
                                            </div>
                                        </template>
                                    </div>
                                @elseif ($section->section_key === 'services')
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div>
                                            <label class="font-medium text-stone-700">Section Heading</label>
                                            <input type="text" x-model="content.heading" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">Intro Line</label>
                                            <input type="text" x-model="content.intro" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                    </div>
                                    <div class="space-y-2 pt-2">
                                        <div class="flex items-center justify-between">
                                            <label class="font-semibold text-stone-800">Items / Services / Menu</label>
                                            <button type="button" @click="addService()" class="rounded-lg bg-stone-100 px-2.5 py-1 font-semibold text-amber-800 hover:bg-stone-200">+ Add Item</button>
                                        </div>
                                        <template x-for="(item, i) in (content.items || [])" :key="i">
                                            <div class="rounded-xl border border-stone-200 bg-stone-50/70 p-3 space-y-2">
                                                <div class="grid grid-cols-12 gap-2">
                                                    <input type="text" x-model="item.category" placeholder="Category" class="col-span-4 rounded-lg border border-stone-300 bg-white px-2.5 py-1.5 text-xs">
                                                    <input type="text" x-model="item.name" placeholder="Item / Service Name" class="col-span-5 rounded-lg border border-stone-300 bg-white px-2.5 py-1.5 text-xs font-medium">
                                                    <input type="text" x-model="item.price" placeholder="Price" class="col-span-2 rounded-lg border border-stone-300 bg-white px-2.5 py-1.5 text-xs">
                                                    <button type="button" @click="removeService(i)" class="col-span-1 rounded-lg border border-rose-200 bg-white text-rose-600 hover:bg-rose-50">&times;</button>
                                                </div>
                                                <input type="text" x-model="item.description" placeholder="Optional description" class="w-full rounded-lg border border-stone-300 bg-white px-2.5 py-1.5 text-xs">
                                            </div>
                                        </template>
                                    </div>
                                @elseif ($section->section_key === 'gallery')
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div>
                                            <label class="font-medium text-stone-700">Heading</label>
                                            <input type="text" x-model="content.heading" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">Intro</label>
                                            <input type="text" x-model="content.intro" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                    </div>
                                    <p class="text-stone-500">Manage uploaded photos in the Photo Manager card below.</p>
                                @elseif ($section->section_key === 'contact')
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div>
                                            <label class="font-medium text-stone-700">Heading</label>
                                            <input type="text" x-model="content.heading" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">Phone</label>
                                            <input type="text" x-model="content.phone" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">Email</label>
                                            <input type="email" x-model="content.email" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">City</label>
                                            <input type="text" x-model="content.city" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="font-medium text-stone-700">Street Address</label>
                                            <input type="text" x-model="content.address" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="font-medium text-stone-700">Opening Hours</label>
                                            <textarea rows="2" x-model="content.hours" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs"></textarea>
                                        </div>
                                        <div class="sm:col-span-2">
                                            <label class="font-medium text-stone-700">Google Maps URL</label>
                                            <input type="url" x-model="content.google_maps_url" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                    </div>
                                @elseif ($section->section_key === 'footer')
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div>
                                            <label class="font-medium text-stone-700">Footer Business Name</label>
                                            <input type="text" x-model="content.business_name" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                        <div>
                                            <label class="font-medium text-stone-700">Footer Tagline</label>
                                            <input type="text" x-model="content.tagline" class="mt-1 w-full rounded-lg border border-stone-300 px-3 py-2 text-xs">
                                        </div>
                                    </div>
                                    <div class="space-y-2 pt-2">
                                        <div class="flex items-center justify-between">
                                            <label class="font-semibold text-stone-800">Social Links</label>
                                            <button type="button" @click="addSocial()" class="text-amber-700 font-semibold">+ Add Link</button>
                                        </div>
                                        <template x-for="(soc, i) in (content.social_links || [])" :key="i">
                                            <div class="grid grid-cols-12 gap-2">
                                                <input type="text" x-model="soc.platform" placeholder="instagram" class="col-span-3 rounded-lg border border-stone-300 px-2 py-1.5 text-xs">
                                                <input type="url" x-model="soc.url" placeholder="https://..." class="col-span-6 rounded-lg border border-stone-300 px-2 py-1.5 text-xs">
                                                <input type="text" x-model="soc.handle" placeholder="@handle" class="col-span-2 rounded-lg border border-stone-300 px-2 py-1.5 text-xs">
                                                <button type="button" @click="removeSocial(i)" class="col-span-1 rounded border border-rose-200 text-rose-600">&times;</button>
                                            </div>
                                        </template>
                                    </div>
                                @endif

                                @if (!empty($section->source_citations))
                                    <p class="text-[11px] text-stone-400">
                                        Sources: {{ implode(' · ', $section->source_citations) }}
                                    </p>
                                @endif

                                <div class="flex justify-end pt-2">
                                    <button type="button" @click="saveSection()" :disabled="saving"
                                        class="rounded-xl bg-stone-900 px-4 py-2 text-xs font-semibold text-white hover:bg-stone-800 disabled:opacity-60">
                                        <span x-text="saving ? 'Saving...' : 'Save Section'"></span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    @endforeach

                    {{-- Photo Manager Card --}}
                    <div class="rounded-2xl border border-stone-200 bg-white p-5 shadow-xs space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-sm font-semibold text-stone-900">Uploaded Photos ({{ $project->mediaAssets->count() }})</h3>
                            <form action="{{ route('projects.media.store', $project) }}" method="POST" enctype="multipart/form-data" class="flex items-center gap-2">
                                @csrf
                                <input type="file" name="photos[]" multiple accept="image/*" required class="text-xs text-stone-600 max-w-[200px]">
                                <button type="submit" class="rounded-lg bg-stone-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-stone-800">Upload</button>
                            </form>
                        </div>

                        @if ($project->mediaAssets->isNotEmpty())
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                @foreach ($project->mediaAssets as $asset)
                                    <div class="rounded-xl border border-stone-200 p-3 text-xs space-y-2">
                                        <img src="{{ $asset->publicUrl() }}" alt="{{ $asset->original_name }}" class="h-28 w-full rounded-lg object-cover">
                                        <form action="{{ route('projects.media.update', [$project, $asset]) }}" method="POST" class="space-y-1.5">
                                            @csrf
                                            @method('PATCH')
                                            <select name="usage_role" class="w-full rounded-lg border border-stone-300 px-2 py-1 text-xs">
                                                <option value="hero" @selected($asset->usage_role === 'hero')>Hero Photo</option>
                                                <option value="gallery" @selected($asset->usage_role === 'gallery')>Gallery Photo</option>
                                                <option value="menu_scan" @selected($asset->usage_role === 'menu_scan')>Menu Scan (Hide from Gallery)</option>
                                                <option value="unused" @selected($asset->usage_role === 'unused')>Hidden</option>
                                            </select>
                                            <input type="text" name="caption" value="{{ $asset->caption }}" placeholder="Optional caption"
                                                class="w-full rounded-lg border border-stone-300 px-2 py-1 text-xs">
                                            <div class="flex items-center justify-between gap-2 pt-1">
                                                <button type="submit" class="rounded bg-stone-900 px-2.5 py-1 text-white font-medium">Update</button>
                                                <button type="submit" form="delete-media-{{ $asset->id }}"
                                                    class="rounded border border-rose-200 px-2 py-1 text-rose-700 hover:bg-rose-50">Remove</button>
                                            </div>
                                        </form>
                                        <form id="delete-media-{{ $asset->id }}" action="{{ route('projects.media.destroy', [$project, $asset]) }}" method="POST" class="hidden">
                                            @csrf
                                            @method('DELETE')
                                        </form>
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Right: Live Preview Pane --}}
                <div class="lg:col-span-6 min-w-0 lg:sticky lg:top-20">
                    <div class="rounded-2xl border border-stone-200 bg-white shadow-sm overflow-hidden">
                        <div class="flex items-center justify-between border-b border-stone-200 bg-stone-100 px-4 py-2.5">
                            <div class="flex items-center gap-2 text-xs font-medium text-stone-700">
                                <span>Live Preview</span>
                                <span class="text-stone-400">·</span>
                                <button type="button" @click="previewDevice = 'desktop'" class="rounded px-2 py-0.5"
                                    :class="previewDevice === 'desktop' ? 'bg-stone-900 text-white' : 'hover:bg-stone-200'">Desktop</button>
                                <button type="button" @click="previewDevice = 'mobile'" class="rounded px-2 py-0.5"
                                    :class="previewDevice === 'mobile' ? 'bg-stone-900 text-white' : 'hover:bg-stone-200'">Mobile</button>
                            </div>
                            <button type="button" @click="refreshPreview()" class="text-xs font-semibold text-amber-800 hover:underline">
                                Refresh Preview
                            </button>
                        </div>
                        <div class="bg-stone-200/70 p-3 flex justify-center">
                            <iframe
                                :src="'{{ route('projects.preview', $project) }}?t=' + previewTick"
                                class="rounded-xl border border-stone-300 bg-white shadow-sm transition-all duration-200"
                                :class="previewDevice === 'mobile' ? 'w-[390px] h-[720px]' : 'w-full h-[760px]'"
                                title="Website Preview"></iframe>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>

    {{-- TAB 3: SOURCES, ADD INPUTS & LOGS --}}
    <div x-show="tab === 'sources'" x-cloak class="space-y-6">
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
            {{-- Add more sources form --}}
            <div class="lg:col-span-5">
                <form action="{{ route('projects.sources.store', $project) }}" method="POST" enctype="multipart/form-data"
                    class="rounded-2xl border border-stone-200 bg-white p-6 shadow-xs space-y-4">
                    @csrf
                    <h2 class="text-base font-semibold text-stone-900">Add More Inputs &amp; Re-analyze</h2>
                    <p class="text-xs text-stone-500">Upload extra PDFs, updated price lists, photos, or paste text/links from blocked social profiles.</p>

                    <div>
                        <label class="block text-xs font-medium text-stone-700">Additional Notes / Bio / Hours</label>
                        <textarea name="notes" rows="3" placeholder="Paste Instagram bio, hours, phone, or details..."
                            class="mt-1 w-full rounded-xl border border-stone-300 px-3 py-2 text-xs"></textarea>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-stone-700">Social / Website URL(s) (one per line)</label>
                        <textarea name="social_links_text" rows="2" placeholder="https://..."
                            class="mt-1 w-full rounded-xl border border-stone-300 px-3 py-2 text-xs"></textarea>
                    </div>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3 text-xs">
                        <label class="block">
                            <span class="font-medium text-stone-700">PDF / Docs</span>
                            <input type="file" name="documents[]" multiple accept=".pdf,.txt,.md" class="mt-1 w-full text-[11px]">
                        </label>
                        <label class="block">
                            <span class="font-medium text-stone-700">Price Lists</span>
                            <input type="file" name="price_lists[]" multiple accept=".csv,.tsv,.xlsx,.pdf,.txt,.md,.json,image/*" class="mt-1 w-full text-[11px]">
                        </label>
                        <label class="block">
                            <span class="font-medium text-stone-700">Photos</span>
                            <input type="file" name="photos[]" multiple accept="image/*" class="mt-1 w-full text-[11px]">
                        </label>
                    </div>

                    <button type="submit" class="w-full rounded-xl bg-stone-900 px-4 py-2.5 text-xs font-semibold text-white hover:bg-stone-800">
                        Ingest &amp; Reconcile New Sources
                    </button>
                </form>
            </div>

            {{-- Source Inspector --}}
            <div class="lg:col-span-7 space-y-4">
                <div class="rounded-2xl border border-stone-200 bg-white p-6 shadow-xs">
                    <h2 class="text-base font-semibold text-stone-900">Ingested Sources ({{ $project->sources->count() }})</h2>
                    <div class="mt-4 space-y-3">
                        @foreach ($project->sources as $source)
                            <div class="rounded-xl border border-stone-200 p-4 text-xs space-y-1.5">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-2">
                                        <span class="rounded bg-stone-100 px-2 py-0.5 font-semibold text-stone-700">{{ $source->source_type }}</span>
                                        <span class="font-semibold text-stone-900">{{ $source->label }}</span>
                                        @if (!$source->is_selected)
                                            <span class="rounded-full bg-stone-200 px-2 py-0.5 text-[10px] text-stone-600">Unselected Candidate</span>
                                        @endif
                                    </div>
                                    <div class="flex items-center gap-1.5">
                                        @if ($source->hasSecurityFlags())
                                            <span class="rounded-full bg-rose-100 px-2 py-0.5 font-semibold text-rose-800">
                                                {{ count($source->security_flags) }} Threat(s) Stripped
                                            </span>
                                        @endif
                                        <span class="rounded-full px-2 py-0.5 font-medium
                                            {{ $source->fetch_status === 'extracted' ? 'bg-emerald-100 text-emerald-800' : ($source->isBlocked() ? 'bg-amber-100 text-amber-800' : 'bg-stone-100 text-stone-700') }}">
                                            {{ str_replace('_', ' ', $source->fetch_status) }}
                                        </span>
                                    </div>
                                </div>
                                @if ($source->source_url)
                                    <p class="text-stone-500 break-all">{{ $source->source_url }}</p>
                                @endif
                                @if ($source->status_message)
                                    <p class="text-stone-600">{{ $source->status_message }}</p>
                                @endif
                                @if ($source->raw_excerpt)
                                    <details class="pt-1">
                                        <summary class="cursor-pointer text-amber-800 font-medium">View sanitized extracted text</summary>
                                        <pre class="mt-2 max-h-40 overflow-y-auto whitespace-pre-wrap rounded-lg bg-stone-50 p-2.5 text-[11px] text-stone-700">{{ $source->raw_excerpt }}</pre>
                                    </details>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>

                {{-- AI Generation Logs --}}
                <div class="rounded-2xl border border-stone-200 bg-white p-6 shadow-xs">
                    <h3 class="text-sm font-semibold text-stone-900">AI &amp; Fallback Audit Log</h3>
                    @if ($project->generationLogs->isEmpty())
                        <p class="mt-2 text-xs text-stone-500">No generation attempts logged yet.</p>
                    @else
                        <div class="mt-3 space-y-2 text-xs">
                            @foreach ($project->generationLogs as $log)
                                <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-stone-100 bg-stone-50 px-3 py-2">
                                    <div>
                                        <span class="font-semibold text-stone-800">{{ $log->action }}</span>
                                        @if ($log->section_key)
                                            <span class="text-stone-500">({{ $log->section_key }})</span>
                                        @endif
                                        <span class="text-stone-500">· {{ $log->provider }}{{ $log->model ? " / {$log->model}" : '' }}</span>
                                    </div>
                                    <div class="flex items-center gap-2">
                                        <span class="rounded-full px-2 py-0.5 font-medium {{ $log->status === 'success' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">
                                            {{ $log->status }}
                                        </span>
                                        <span class="text-stone-400">{{ $log->duration_ms }}ms</span>
                                    </div>
                                    @if ($log->error_message)
                                        <p class="w-full text-[11px] text-amber-900">{{ $log->error_message }}</p>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
