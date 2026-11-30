<?php

return [
    'web_search' => [
        'enabled' => filter_var(env('WEB_SEARCH_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'timeout' => (int) env('WEB_SCRAPER_TIMEOUT', 10),
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'allow_private_ips' => filter_var(env('WEB_SCRAPER_ALLOW_PRIVATE_IPS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'uploads' => [
        'max_file_kb' => 15360,
        'max_files_per_upload' => 20,
    ],

    'themes' => [
        'editorial_warm' => [
            'name' => 'Warm Editorial',
            'description' => 'Rich cream surfaces, espresso ink, and warm terracotta accents — ideal for cafes, bakeries, hospitality, and artisans.',
            'primary' => '#1c1917',
            'accent' => '#c2410c',
            'background' => '#faf7f2',
            'surface' => '#ffffff',
            'muted' => '#57534e',
            'font_pair' => 'serif_editorial',
        ],
        'modern_studio' => [
            'name' => 'Modern Studio',
            'description' => 'Crisp slate contrast, indigo accents, and clean geometric typography — great for agencies, clinics, salons, and tech.',
            'primary' => '#0f172a',
            'accent' => '#4f46e5',
            'background' => '#f8fafc',
            'surface' => '#ffffff',
            'muted' => '#475569',
            'font_pair' => 'modern_sans',
        ],
        'botanical_craft' => [
            'name' => 'Botanical Craft',
            'description' => 'Deep forest greens, sage surfaces, and golden amber touches — great for florists, wellness, spas, and organic shops.',
            'primary' => '#14332a',
            'accent' => '#059669',
            'background' => '#f4f8f5',
            'surface' => '#ffffff',
            'muted' => '#3f6256',
            'font_pair' => 'warm_craft',
        ],
        'midnight_atelier' => [
            'name' => 'Midnight Atelier',
            'description' => 'Dramatic charcoal backdrop with warm gold highlights — suited for fine dining, barbershops, architecture, and luxury.',
            'primary' => '#f8fafc',
            'accent' => '#d97706',
            'background' => '#111827',
            'surface' => '#1f2937',
            'muted' => '#9ca3af',
            'font_pair' => 'serif_editorial',
            'dark' => true,
        ],
    ],
];
