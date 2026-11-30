@php
    $theme = $site['theme_config'] ?? config('builder.themes.editorial_warm');
    $primary = $theme['primary'] ?? '#1c1917';
    $accent = $theme['accent'] ?? '#c2410c';
    $bg = $theme['background'] ?? '#faf7f2';
    $surface = $theme['surface'] ?? '#ffffff';
    $muted = $theme['muted'] ?? '#57534e';
    $isDark = (bool) ($theme['dark'] ?? false);
    $fontPair = $theme['font_pair'] ?? 'serif_editorial';
    $sectionsByKey = collect($site['sections'] ?? [])->keyBy('section_key');
    $sectionsList = $site['sections'] ?? [];
    $businessName = $site['business_name'] ?? 'Business Website';
    $hero = $sectionsByKey->get('hero')['content'] ?? [];
    $contact = $sectionsByKey->get('contact')['content'] ?? [];
    $footer = $sectionsByKey->get('footer')['content'] ?? [];
@endphp
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $businessName }}{{ !empty($site['city']) ? ' — '.$site['city'] : '' }}</title>
    @if (!empty($hero['subheadline']))
        <meta name="description" content="{{ $hero['subheadline'] }}">
    @endif
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=dm-sans:400,500,700|fraunces:600,700|inter:400,500,600|playfair-display:600,700|plus-jakarta-sans:500,600,700" rel="stylesheet" />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        :root {
            --site-bg: {{ $bg }};
            --site-surface: {{ $surface }};
            --site-primary: {{ $primary }};
            --site-accent: {{ $accent }};
            --site-muted: {{ $muted }};
        }
        body {
            background-color: var(--site-bg);
            color: var(--site-primary);
            font-family: {{ $fontPair === 'modern_sans' ? "'Plus Jakarta Sans', 'Inter', sans-serif" : ($fontPair === 'warm_craft' ? "'DM Sans', sans-serif" : "'Inter', sans-serif") }};
        }
        .font-display {
            font-family: {{ $fontPair === 'modern_sans' ? "'Plus Jakarta Sans', sans-serif" : ($fontPair === 'warm_craft' ? "'Fraunces', serif" : "'Playfair Display', serif") }};
        }
    </style>

    @php
        $jsonLd = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            'name' => $businessName,
            'description' => $hero['subheadline'] ?? null,
            'telephone' => $contact['phone'] ?: null,
            'email' => $contact['email'] ?: null,
            'address' => $contact['address'] ?: ($site['city'] ?? null),
        ]);
    @endphp
    <script type="application/ld+json">{!! json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
</head>
<body class="min-h-screen flex flex-col antialiased" x-data="{ lightboxUrl: null, lightboxCaption: '' }">
    @if ($isPreview)
        <div class="sticky top-0 z-50 border-b border-amber-300 bg-amber-100 px-4 py-2 text-xs font-medium text-amber-950 flex flex-wrap items-center justify-between gap-2">
            <span><strong>Draft Preview</strong> — Showing live studio edits (not yet visible to the public until published).</span>
            <a href="{{ route('projects.show', $project) }}" class="underline font-semibold hover:text-amber-800">Back to Studio</a>
        </div>
    @endif

    {{-- Top Navigation --}}
    <header class="border-b {{ $isDark ? 'border-white/10 bg-gray-900/80' : 'border-black/10 bg-white/80' }} backdrop-blur sticky {{ $isPreview ? 'top-8' : 'top-0' }} z-40">
        <div class="mx-auto flex max-w-6xl items-center justify-between px-4 py-4 sm:px-6 lg:px-8">
            <a href="#top" class="font-display text-xl font-bold tracking-tight" style="color: var(--site-primary)">
                {{ $businessName }}
            </a>
            <nav class="hidden md:flex items-center gap-6 text-sm font-medium" style="color: var(--site-muted)">
                @foreach ($sectionsList as $sec)
                    @if (in_array($sec['section_key'], ['about', 'services', 'gallery', 'contact'], true))
                        <a href="#{{ $sec['section_key'] }}" class="transition hover:opacity-80">{{ $sec['title'] }}</a>
                    @endif
                @endforeach
            </nav>
            @if (!empty($hero['cta_label']))
                <a href="{{ $hero['cta_href'] ?? '#contact' }}"
                    class="rounded-full px-4 py-2 text-xs font-semibold text-white shadow-sm transition hover:opacity-90"
                    style="background-color: var(--site-accent)">
                    {{ $hero['cta_label'] }}
                </a>
            @endif
        </div>
    </header>

    <main id="top" class="flex-1">
        @foreach ($sectionsList as $sec)
            @php
                $key = $sec['section_key'];
                $c = $sec['content'] ?? [];
            @endphp

            @if ($key === 'hero')
                <section class="mx-auto max-w-6xl px-4 py-14 sm:px-6 sm:py-20 lg:px-8">
                    <div class="grid grid-cols-1 items-center gap-10 {{ !empty($c['hero_image_url']) ? 'lg:grid-cols-12' : '' }}">
                        <div class="{{ !empty($c['hero_image_url']) ? 'lg:col-span-6' : 'mx-auto max-w-3xl text-center' }}">
                            @if (!empty($c['eyebrow']))
                                <span class="inline-block rounded-full px-3.5 py-1 text-xs font-semibold uppercase tracking-wider {{ $isDark ? 'bg-white/10' : 'bg-black/5' }}" style="color: var(--site-accent)">
                                    {{ $c['eyebrow'] }}
                                </span>
                            @endif
                            <h1 class="font-display mt-4 text-4xl font-bold tracking-tight sm:text-5xl lg:text-6xl leading-[1.08]" style="color: var(--site-primary)">
                                {{ $c['headline'] ?? $businessName }}
                            </h1>
                            @if (!empty($c['subheadline']))
                                <p class="mt-5 text-lg leading-relaxed" style="color: var(--site-muted)">
                                    {{ $c['subheadline'] }}
                                </p>
                            @endif
                            <div class="mt-8 flex flex-wrap gap-3 {{ empty($c['hero_image_url']) ? 'justify-center' : '' }}">
                                @if (!empty($c['cta_label']))
                                    <a href="{{ $c['cta_href'] ?? '#contact' }}"
                                        class="inline-flex items-center rounded-full px-6 py-3 text-sm font-semibold text-white shadow-md transition hover:opacity-90"
                                        style="background-color: var(--site-accent)">
                                        {{ $c['cta_label'] }}
                                    </a>
                                @endif
                                @if (!empty($c['secondary_cta_label']))
                                    <a href="{{ $c['secondary_cta_href'] ?? '#services' }}"
                                        class="inline-flex items-center rounded-full border px-6 py-3 text-sm font-semibold transition {{ $isDark ? 'border-white/20 hover:bg-white/10' : 'border-black/15 hover:bg-black/5' }}"
                                        style="color: var(--site-primary)">
                                        {{ $c['secondary_cta_label'] }}
                                    </a>
                                @endif
                            </div>
                        </div>

                        @if (!empty($c['hero_image_url']))
                            <div class="lg:col-span-6">
                                <div class="overflow-hidden rounded-3xl shadow-xl ring-1 {{ $isDark ? 'ring-white/10' : 'ring-black/10' }}">
                                    <img src="{{ $c['hero_image_url'] }}" alt="{{ $c['headline'] ?? $businessName }}" class="aspect-[4/3] w-full object-cover">
                                </div>
                            </div>
                        @endif
                    </div>
                </section>
            @elseif ($key === 'about' && (!empty($c['paragraphs']) || !empty($c['highlights'])))
                <section id="about" class="border-t {{ $isDark ? 'border-white/10' : 'border-black/10' }} py-16">
                    <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                        <div class="grid grid-cols-1 gap-10 lg:grid-cols-12">
                            <div class="lg:col-span-4">
                                <h2 class="font-display text-3xl font-bold tracking-tight" style="color: var(--site-primary)">
                                    {{ $c['heading'] ?? 'About Us' }}
                                </h2>
                            </div>
                            <div class="lg:col-span-8 space-y-4">
                                @foreach ($c['paragraphs'] ?? [] as $para)
                                    <p class="text-base leading-relaxed" style="color: var(--site-muted)">{{ $para }}</p>
                                @endforeach

                                @if (!empty($c['highlights']))
                                    <div class="mt-6 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        @foreach ($c['highlights'] as $highlight)
                                            <div class="rounded-2xl p-4 ring-1 {{ $isDark ? 'ring-white/10' : 'ring-black/10' }}" style="background-color: var(--site-surface)">
                                                <p class="text-sm font-medium" style="color: var(--site-primary)">{{ $highlight }}</p>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                </section>
            @elseif ($key === 'services' && !empty($c['items']))
                @php
                    $grouped = collect($c['items'])->groupBy(fn ($item) => $item['category'] ?: 'General');
                @endphp
                <section id="services" class="border-t {{ $isDark ? 'border-white/10' : 'border-black/10' }} py-16">
                    <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                        <div class="max-w-2xl">
                            <h2 class="font-display text-3xl font-bold tracking-tight" style="color: var(--site-primary)">
                                {{ $c['heading'] ?? 'Services & Pricing' }}
                            </h2>
                            @if (!empty($c['intro']))
                                <p class="mt-2 text-base" style="color: var(--site-muted)">{{ $c['intro'] }}</p>
                            @endif
                        </div>

                        <div class="mt-10 space-y-10">
                            @foreach ($grouped as $categoryName => $items)
                                <div>
                                    @if ($grouped->count() > 1 || $categoryName !== 'General')
                                        <h3 class="text-xs font-bold uppercase tracking-widest mb-4" style="color: var(--site-accent)">
                                            {{ $categoryName }}
                                        </h3>
                                    @endif
                                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                        @foreach ($items as $item)
                                            <div class="flex items-start justify-between gap-4 rounded-2xl p-5 shadow-xs ring-1 {{ $isDark ? 'ring-white/10' : 'ring-black/10' }}" style="background-color: var(--site-surface)">
                                                <div>
                                                    <h4 class="text-base font-semibold" style="color: var(--site-primary)">{{ $item['name'] }}</h4>
                                                    @if (!empty($item['description']))
                                                        <p class="mt-1 text-sm" style="color: var(--site-muted)">{{ $item['description'] }}</p>
                                                    @endif
                                                </div>
                                                @if (!empty($item['price']))
                                                    <span class="shrink-0 rounded-full px-3 py-1 text-sm font-semibold" style="background-color: color-mix(in srgb, var(--site-accent) 14%, transparent); color: var(--site-accent)">
                                                        {{ $item['price'] }}
                                                    </span>
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </section>
            @elseif ($key === 'gallery' && !empty($c['photos']))
                <section id="gallery" class="border-t {{ $isDark ? 'border-white/10' : 'border-black/10' }} py-16">
                    <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                        <h2 class="font-display text-3xl font-bold tracking-tight" style="color: var(--site-primary)">
                            {{ $c['heading'] ?? 'Gallery' }}
                        </h2>
                        @if (!empty($c['intro']))
                            <p class="mt-2 text-base" style="color: var(--site-muted)">{{ $c['intro'] }}</p>
                        @endif

                        <div class="mt-8 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($c['photos'] as $photo)
                                <button type="button"
                                    @click="lightboxUrl = @js($photo['url']); lightboxCaption = @js($photo['caption'] ?? '');"
                                    class="group relative overflow-hidden rounded-2xl text-left shadow-sm ring-1 {{ $isDark ? 'ring-white/10' : 'ring-black/10' }}"
                                    style="background-color: var(--site-surface)">
                                    <img src="{{ $photo['url'] }}" alt="{{ $photo['alt'] ?? $businessName }}"
                                        class="aspect-[4/3] w-full object-cover transition duration-300 group-hover:scale-105">
                                    @if (!empty($photo['caption']))
                                        <div class="p-3.5 text-sm font-medium" style="color: var(--site-primary)">
                                            {{ $photo['caption'] }}
                                        </div>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                    </div>
                </section>
            @elseif ($key === 'contact')
                @php
                    $hasContactInfo = !empty($c['phone']) || !empty($c['email']) || !empty($c['address']) || !empty($c['hours']) || !empty($c['google_maps_url']) || !empty($c['external_website']);
                @endphp
                @if ($hasContactInfo)
                    <section id="contact" class="border-t {{ $isDark ? 'border-white/10' : 'border-black/10' }} py-16">
                        <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
                            <h2 class="font-display text-3xl font-bold tracking-tight" style="color: var(--site-primary)">
                                {{ $c['heading'] ?? 'Visit & Contact' }}
                            </h2>

                            <div class="mt-8 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
                                @if (!empty($c['address']) || !empty($c['city']))
                                    <div class="rounded-2xl p-6 ring-1 {{ $isDark ? 'ring-white/10' : 'ring-black/10' }}" style="background-color: var(--site-surface)">
                                        <span class="text-xs font-bold uppercase tracking-wider" style="color: var(--site-accent)">Location</span>
                                        <p class="mt-2 text-base font-medium" style="color: var(--site-primary)">
                                            {{ $c['address'] ?: $c['city'] }}
                                        </p>
                                        @if (!empty($c['google_maps_url']))
                                            <a href="{{ $c['google_maps_url'] }}" target="_blank" rel="noopener noreferrer"
                                                class="mt-3 inline-block text-xs font-semibold underline" style="color: var(--site-accent)">
                                                View on Google Maps &rarr;
                                            </a>
                                        @endif
                                    </div>
                                @endif

                                @if (!empty($c['phone']) || !empty($c['email']))
                                    <div class="rounded-2xl p-6 ring-1 {{ $isDark ? 'ring-white/10' : 'ring-black/10' }}" style="background-color: var(--site-surface)">
                                        <span class="text-xs font-bold uppercase tracking-wider" style="color: var(--site-accent)">Direct Contact</span>
                                        <div class="mt-2 space-y-1.5 text-base font-medium">
                                            @if (!empty($c['phone']))
                                                <p><a href="tel:{{ preg_replace('/[^+\d]/', '', $c['phone']) }}" class="hover:underline" style="color: var(--site-primary)">{{ $c['phone'] }}</a></p>
                                            @endif
                                            @if (!empty($c['email']))
                                                <p><a href="mailto:{{ $c['email'] }}" class="hover:underline break-all" style="color: var(--site-primary)">{{ $c['email'] }}</a></p>
                                            @endif
                                        </div>
                                    </div>
                                @endif

                                @if (!empty($c['hours']))
                                    <div class="rounded-2xl p-6 ring-1 {{ $isDark ? 'ring-white/10' : 'ring-black/10' }}" style="background-color: var(--site-surface)">
                                        <span class="text-xs font-bold uppercase tracking-wider" style="color: var(--site-accent)">Opening Hours</span>
                                        <p class="mt-2 whitespace-pre-line text-sm leading-relaxed font-medium" style="color: var(--site-primary)">{{ $c['hours'] }}</p>
                                    </div>
                                @endif
                            </div>
                        </div>
                    </section>
                @endif
            @endif
        @endforeach
    </main>

    {{-- Footer --}}
    <footer class="border-t {{ $isDark ? 'border-white/10' : 'border-black/10' }} py-10" style="background-color: var(--site-surface)">
        <div class="mx-auto flex max-w-6xl flex-col gap-4 px-4 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8">
            <div>
                <p class="font-display text-lg font-bold" style="color: var(--site-primary)">{{ $footer['business_name'] ?? $businessName }}</p>
                @if (!empty($footer['tagline']))
                    <p class="text-xs mt-0.5" style="color: var(--site-muted)">{{ $footer['tagline'] }}</p>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-3">
                @foreach ($footer['social_links'] ?? [] as $social)
                    <a href="{{ $social['url'] }}" target="_blank" rel="noopener noreferrer"
                        class="inline-flex items-center gap-1.5 rounded-full border px-3.5 py-1.5 text-xs font-medium transition {{ $isDark ? 'border-white/15 hover:bg-white/10' : 'border-black/15 hover:bg-black/5' }}"
                        style="color: var(--site-primary)">
                        <span>{{ ucfirst(str_replace('_', ' ', $social['platform'] ?? 'Social')) }}</span>
                        @if (!empty($social['handle']))
                            <span style="color: var(--site-muted)">{{ $social['handle'] }}</span>
                        @endif
                    </a>
                @endforeach
                @if (!empty($footer['google_maps_url']))
                    <a href="{{ $footer['google_maps_url'] }}" target="_blank" rel="noopener noreferrer"
                        class="inline-flex items-center rounded-full border px-3.5 py-1.5 text-xs font-medium transition {{ $isDark ? 'border-white/15 hover:bg-white/10' : 'border-black/15 hover:bg-black/5' }}"
                        style="color: var(--site-primary)">
                        Google Listing
                    </a>
                @endif
            </div>
        </div>
    </footer>

    {{-- Lightbox Modal --}}
    <div x-show="lightboxUrl" x-cloak @click.self="lightboxUrl = null" @keydown.escape.window="lightboxUrl = null"
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4 backdrop-blur-sm">
        <div class="relative max-w-3xl w-full overflow-hidden rounded-2xl bg-stone-950 shadow-2xl">
            <button type="button" @click="lightboxUrl = null" class="absolute right-3 top-3 rounded-full bg-black/60 px-3 py-1 text-sm text-white hover:bg-black">Close &times;</button>
            <img :src="lightboxUrl" :alt="lightboxCaption" class="max-h-[80vh] w-full object-contain">
            <div x-show="lightboxCaption" class="px-4 py-3 text-sm text-stone-200" x-text="lightboxCaption"></div>
        </div>
    </div>
</body>
</html>
