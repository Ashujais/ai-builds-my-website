<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WebsiteSection extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'section_key',
        'title',
        'sort_order',
        'is_visible',
        'content',
        'source_citations',
        'generation_mode',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'content' => 'array',
            'source_citations' => 'array',
            'is_visible' => 'boolean',
            'sort_order' => 'integer',
            'version' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(SectionRevision::class)->orderByDesc('version')->orderByDesc('id');
    }
}
