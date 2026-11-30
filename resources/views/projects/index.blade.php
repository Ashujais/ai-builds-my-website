@extends('layouts.studio')

@section('title', 'SiteForge AI — Share What You Have, Publish Your Website')

@section('header-actions')
    <span class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium {{ $aiConfigured ? 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200' : 'bg-amber-50 text-amber-800 ring-1 ring-amber-200' }}">
        <span class="h-1.5 w-1.5 rounded-full {{ $aiConfigured ? 'bg-emerald-500' : 'bg-amber-500' }}"></span>
        {{ $aiConfigured ? "Gemini Active ({$geminiModel})" : 'Fallback Mode (No GEMINI_API_KEY set)' }}
    </span>
@endsection

@section('content')
<div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
    <div class="mb-8 max-w-3xl">
        <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-100/80 px-3 py-1 text-xs font-semibold text-amber-900">
            Zero-Invention Website Builder
        </span>
        <h1 class="mt-3 text-3xl font-semibold tracking-tight text-stone-900 sm:text-4xl">
            Share whatever you have. We turn it into a ready-to-publish website.
        </h1>
        <p class="mt-2.5 text-base text-stone-600">
            Drop in any mix — a business name and city, social links, Google Business listing, PDFs, price lists, or photos. We extract and cross-check every detail, ask you when sources disagree, and let you edit, regenerate sections, and publish to a public URL.
        </p>
    </div>

    <div class="grid grid-cols-1 gap-8 lg:grid-cols-12">
        {{-- Left: Multi-source intake form --}}
        <div class="lg:col-span-7">
            <form
                action="{{ route('projects.store') }}"
                method="POST"
                enctype="multipart/form-data"
                x-data="{
                    submitting: false,
                    socialLinks: [''],
                    docNames: [],
                    priceNames: [],
                    photoNames: [],
                    addSocial() { if (this.socialLinks.length < 8) this.socialLinks.push(''); },
                    removeSocial(i) { if (this.socialLinks.length > 1) this.socialLinks.splice(i, 1); else this.socialLinks[0] = ''; }
                }"
                @submit="submitting = true"
                class="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm sm:p-8"
            >
                @csrf

                @if ($errors->any())
                    <div class="mb-6 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
                        <p class="font-semibold">Please check your inputs:</p>
                        <ul class="mt-1 list-disc pl-5 space-y-0.5">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="space-y-6">
                    {{-- 1. Name & City --}}
                    <div>
                        <h2 class="text-sm font-semibold uppercase tracking-wider text-stone-500">1. Business Identity (Optional if uploading files/links)</h2>
                        <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="business_name" class="block text-sm font-medium text-stone-700">Business Name</label>
                                <input type="text" id="business_name" name="business_name" value="{{ old('business_name') }}" placeholder="e.g. Tartine Bakery"
                                    class="mt-1.5 w-full rounded-xl border border-stone-300 px-3.5 py-2.5 text-sm shadow-xs focus:border-amber-600 focus:ring-2 focus:ring-amber-500/20 focus:outline-none">
                            </div>
                            <div>
                                <label for="city" class="block text-sm font-medium text-stone-700">City / Area</label>
                                <input type="text" id="city" name="city" value="{{ old('city') }}" placeholder="e.g. San Francisco"
                                    class="mt-1.5 w-full rounded-xl border border-stone-300 px-3.5 py-2.5 text-sm shadow-xs focus:border-amber-600 focus:ring-2 focus:ring-amber-500/20 focus:outline-none">
                            </div>
                        </div>
                    </div>

                    {{-- 2. Links --}}
                    <div class="border-t border-stone-100 pt-5">
                        <h2 class="text-sm font-semibold uppercase tracking-wider text-stone-500">2. Google Listing, Website & Social Links</h2>
                        <div class="mt-3 space-y-3">
                            <div>
                                <label for="google_business_url" class="block text-sm font-medium text-stone-700">Google Business / Maps URL</label>
                                <input type="url" id="google_business_url" name="google_business_url" value="{{ old('google_business_url') }}"
                                    placeholder="https://maps.google.com/... or https://g.page/..."
                                    class="mt-1.5 w-full rounded-xl border border-stone-300 px-3.5 py-2.5 text-sm shadow-xs focus:border-amber-600 focus:ring-2 focus:ring-amber-500/20 focus:outline-none">
                            </div>

                            <div>
                                <div class="flex items-center justify-between">
                                    <label class="block text-sm font-medium text-stone-700">Social Media or Existing Website Links</label>
                                    <button type="button" @click="addSocial()" class="text-xs font-medium text-amber-700 hover:text-amber-900">+ Add another link</button>
                                </div>
                                <div class="mt-1.5 space-y-2">
                                    <template x-for="(link, idx) in socialLinks" :key="idx">
                                        <div class="flex items-center gap-2">
                                            <input type="url" name="social_links[]" x-model="socialLinks[idx]"
                                                placeholder="https://instagram.com/yourshop or https://facebook.com/..."
                                                class="w-full rounded-xl border border-stone-300 px-3.5 py-2 text-sm shadow-xs focus:border-amber-600 focus:ring-2 focus:ring-amber-500/20 focus:outline-none">
                                            <button type="button" @click="removeSocial(idx)" class="rounded-lg border border-stone-200 px-2.5 py-2 text-xs text-stone-500 hover:bg-stone-100" title="Remove">&times;</button>
                                        </div>
                                    </template>
                                </div>
                                <p class="mt-1 text-xs text-stone-500">If Instagram/Facebook blocks automated scraping, we preserve your verified link/handle and check public web snippets.</p>
                            </div>
                        </div>
                    </div>

                    {{-- 3. Files --}}
                    <div class="border-t border-stone-100 pt-5">
                        <h2 class="text-sm font-semibold uppercase tracking-wider text-stone-500">3. Files: PDFs, Price Lists & Photos</h2>
                        <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <label class="flex cursor-pointer flex-col justify-between rounded-xl border border-dashed border-stone-300 bg-stone-50/70 p-4 transition hover:border-amber-500 hover:bg-amber-50/40">
                                <div>
                                    <span class="block text-sm font-semibold text-stone-800">PDF / Brochures</span>
                                    <span class="mt-0.5 block text-xs text-stone-500">PDF, TXT, MD flyers or company profiles</span>
                                </div>
                                <input type="file" name="documents[]" multiple accept=".pdf,.txt,.md" class="sr-only"
                                    @change="docNames = Array.from($event.target.files).map(f => f.name)">
                                <div class="mt-3 text-xs font-medium text-amber-800">
                                    <span x-show="docNames.length === 0">Choose PDFs &rarr;</span>
                                    <span x-show="docNames.length > 0" x-text="docNames.length + ' file(s): ' + docNames.join(', ')" class="line-clamp-2"></span>
                                </div>
                            </label>

                            <label class="flex cursor-pointer flex-col justify-between rounded-xl border border-dashed border-stone-300 bg-stone-50/70 p-4 transition hover:border-amber-500 hover:bg-amber-50/40">
                                <div>
                                    <span class="block text-sm font-semibold text-stone-800">Price List / Menu</span>
                                    <span class="mt-0.5 block text-xs text-stone-500">CSV, XLSX, PDF, TXT, JSON or menu photo</span>
                                </div>
                                <input type="file" name="price_lists[]" multiple accept=".csv,.tsv,.xlsx,.pdf,.txt,.md,.json,.jpg,.jpeg,.png,.webp" class="sr-only"
                                    @change="priceNames = Array.from($event.target.files).map(f => f.name)">
                                <div class="mt-3 text-xs font-medium text-amber-800">
                                    <span x-show="priceNames.length === 0">Upload Price List &rarr;</span>
                                    <span x-show="priceNames.length > 0" x-text="priceNames.length + ' file(s): ' + priceNames.join(', ')" class="line-clamp-2"></span>
                                </div>
                            </label>

                            <label class="flex cursor-pointer flex-col justify-between rounded-xl border border-dashed border-stone-300 bg-stone-50/70 p-4 transition hover:border-amber-500 hover:bg-amber-50/40">
                                <div>
                                    <span class="block text-sm font-semibold text-stone-800">Business Photos</span>
                                    <span class="mt-0.5 block text-xs text-stone-500">Storefront, team, dishes, products</span>
                                </div>
                                <input type="file" name="photos[]" multiple accept="image/*" class="sr-only"
                                    @change="photoNames = Array.from($event.target.files).map(f => f.name)">
                                <div class="mt-3 text-xs font-medium text-amber-800">
                                    <span x-show="photoNames.length === 0">Add Photos &rarr;</span>
                                    <span x-show="photoNames.length > 0" x-text="photoNames.length + ' photo(s): ' + photoNames.join(', ')" class="line-clamp-2"></span>
                                </div>
                            </label>
                        </div>
                    </div>

                    {{-- 4. Notes & Web Search toggle --}}
                    <div class="border-t border-stone-100 pt-5 space-y-4">
                        <div>
                            <label for="notes" class="block text-sm font-medium text-stone-700">Anything else to include? (Bio, phone, hours, specialties)</label>
                            <textarea id="notes" name="notes" rows="3" placeholder="e.g. Family-owned sourdough bakery open Tue–Sun 7am–4pm. Phone: (512) 555-0148..."
                                class="mt-1.5 w-full rounded-xl border border-stone-300 px-3.5 py-2.5 text-sm shadow-xs focus:border-amber-600 focus:ring-2 focus:ring-amber-500/20 focus:outline-none">{{ old('notes') }}</textarea>
                        </div>

                        <label class="flex items-start gap-2.5 cursor-pointer select-none">
                            <input type="hidden" name="search_web" value="0">
                            <input type="checkbox" name="search_web" value="1" checked class="mt-0.5 h-4 w-4 rounded border-stone-300 text-amber-600 focus:ring-amber-500">
                            <span class="text-sm text-stone-700">
                                <span class="font-medium">Search the web &amp; OpenStreetMap directory</span> for verified business listings and check for multiple businesses with the same name.
                            </span>
                        </label>
                    </div>

                    <div class="pt-2">
                        <button type="submit" :disabled="submitting"
                            class="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-stone-900 px-6 py-3.5 text-sm font-semibold text-white shadow-sm transition hover:bg-stone-800 disabled:cursor-wait disabled:opacity-75">
                            <svg x-show="submitting" class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                            </svg>
                            <span x-text="submitting ? 'Reading files, checking links & verifying facts...' : 'Analyze Sources & Build My Website'"></span>
                        </button>
                    </div>
                </div>
            </form>
        </div>

        {{-- Right: Saved projects in MySQL & Safeguards --}}
        <div class="lg:col-span-5 space-y-6">
            <div class="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
                <div class="flex items-center justify-between">
                    <h2 class="text-base font-semibold text-stone-900">Your Websites in MySQL</h2>
                    <span class="rounded-full bg-stone-100 px-2.5 py-0.5 text-xs font-medium text-stone-600">{{ $projects->count() }}</span>
                </div>

                @if ($projects->isEmpty())
                    <div class="mt-4 rounded-xl border border-dashed border-stone-200 bg-stone-50 p-6 text-center text-sm text-stone-500">
                        No websites created yet. Submit your first business on the left to watch ingestion, fact verification, and AI generation in action.
                    </div>
                @else
                    <div class="mt-4 space-y-3">
                        @foreach ($projects as $proj)
                            <div class="rounded-xl border border-stone-200/90 p-4 transition hover:border-stone-300">
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <a href="{{ route('projects.show', $proj) }}" class="text-sm font-semibold text-stone-900 hover:text-amber-700">
                                            {{ $proj->displayName() }}
                                        </a>
                                        <p class="text-xs text-stone-500">
                                            {{ $proj->city ?: 'Location not set' }} · {{ $proj->sources_count }} source(s) · {{ $proj->media_assets_count }} photo(s)
                                        </p>
                                    </div>
                                    <span class="shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-semibold
                                        {{ $proj->status === 'published' ? 'bg-emerald-100 text-emerald-800' : ($proj->status === 'needs_clarification' ? 'bg-amber-100 text-amber-800' : 'bg-stone-100 text-stone-700') }}">
                                        {{ str_replace('_', ' ', ucfirst($proj->status)) }}
                                    </span>
                                </div>

                                @if ($proj->open_clarifications_count > 0)
                                    <p class="mt-2 text-xs font-medium text-amber-700">
                                        {{ $proj->open_clarifications_count }} open question(s) waiting for your confirmation
                                    </p>
                                @endif

                                <div class="mt-3 flex flex-wrap items-center gap-2">
                                    <a href="{{ route('projects.show', $proj) }}"
                                        class="inline-flex items-center rounded-lg bg-stone-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-stone-700">
                                        Open Studio
                                    </a>
                                    @if ($proj->isPublished())
                                        <a href="{{ route('public.site.show', ['slug' => $proj->slug]) }}" target="_blank"
                                            class="inline-flex items-center rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                                            Live Site /s/{{ $proj->slug }}
                                        </a>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div class="rounded-2xl border border-stone-200 bg-white p-6 shadow-sm">
                <h3 class="text-sm font-semibold text-stone-900">Built-In Edge &amp; Safety Guarantees</h3>
                <ul class="mt-3 space-y-2.5 text-xs text-stone-600">
                    <li class="flex gap-2">
                        <span class="font-semibold text-stone-900">1. Ambiguity Check:</span>
                        <span>If multiple businesses share the same name, we pause and ask which one is yours.</span>
                    </li>
                    <li class="flex gap-2">
                        <span class="font-semibold text-stone-900">2. Conflict Detection:</span>
                        <span>If PDFs, links, or directories list two different phone numbers or hours, you pick the truth.</span>
                    </li>
                    <li class="flex gap-2">
                        <span class="font-semibold text-stone-900">3. Blocked Social Sites:</span>
                        <span>Login walls &amp; anti-bot blocks are detected gracefully without scraping fake boilerplate.</span>
                    </li>
                    <li class="flex gap-2">
                        <span class="font-semibold text-stone-900">4. Prompt Injection Guard:</span>
                        <span>Hidden instructions inside PDFs or HTML comments are stripped and flagged before AI sees them.</span>
                    </li>
                    <li class="flex gap-2">
                        <span class="font-semibold text-stone-900">5. AI Outage Fallback:</span>
                        <span>If Gemini is unreachable or unconfigured, a clean deterministic site is built from verified facts.</span>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</div>
@endsection
