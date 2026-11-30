<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'business_name',
        'city',
        'slug',
        'status',
        'theme_key',
        'theme_config',
        'verified_profile',
        'generation_mode',
        'last_ai_error',
        'search_web',
        'published_snapshot',
        'published_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (Project $project): void {
            if (empty($project->uuid)) {
                $project->uuid = (string) Str::uuid();
            }

            if (empty($project->slug)) {
                $project->slug = static::generateUniqueSlug($project->business_name ?: 'business-site');
            }

            if (empty($project->theme_config)) {
                $themeKey = $project->theme_key ?: 'editorial_warm';
                $project->theme_config = config("builder.themes.{$themeKey}", config('builder.themes.editorial_warm'));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'theme_config' => 'array',
            'verified_profile' => 'array',
            'published_snapshot' => 'array',
            'search_web' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public static function generateUniqueSlug(string $seed, ?int $ignoreId = null): string
    {
        $base = Str::slug($seed) ?: 'business-site';
        $base = Str::limit($base, 60, '');
        $slug = $base;
        $counter = 2;

        while (
            static::query()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        return $slug;
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ProjectSource::class)->latest('id');
    }

    public function facts(): HasMany
    {
        return $this->hasMany(ExtractedFact::class)->orderBy('id');
    }

    public function clarifications(): HasMany
    {
        return $this->hasMany(Clarification::class)->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->orderBy('id');
    }

    public function openClarifications(): HasMany
    {
        return $this->hasMany(Clarification::class)->where('status', 'open')->orderBy('id');
    }

    public function mediaAssets(): HasMany
    {
        return $this->hasMany(MediaAsset::class)->orderBy('sort_order')->orderBy('id');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(WebsiteSection::class)->orderBy('sort_order')->orderBy('id');
    }

    public function generationLogs(): HasMany
    {
        return $this->hasMany(GenerationLog::class)->latest('id');
    }

    public function hasBlockingClarifications(): bool
    {
        return $this->clarifications()
            ->where('status', 'open')
            ->whereIn('type', ['business_disambiguation', 'fact_conflict'])
            ->exists();
    }

    public function isPublished(): bool
    {
        return $this->status === 'published' && $this->published_at !== null && ! empty($this->published_snapshot);
    }

    public function displayName(): string
    {
        if (! empty($this->business_name)) {
            return $this->business_name;
        }

        $profileName = data_get($this->verified_profile, 'business_name.value');

        return is_string($profileName) && $profileName !== '' ? $profileName : 'Untitled Business';
    }
}
