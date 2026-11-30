<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProjectSource extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'source_type',
        'label',
        'source_url',
        'file_path',
        'mime_type',
        'file_size',
        'content_hash',
        'fetch_status',
        'status_message',
        'raw_excerpt',
        'extracted_payload',
        'security_flags',
        'is_selected',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'extracted_payload' => 'array',
            'security_flags' => 'array',
            'is_selected' => 'boolean',
            'file_size' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function facts(): HasMany
    {
        return $this->hasMany(ExtractedFact::class);
    }

    public function mediaAssets(): HasMany
    {
        return $this->hasMany(MediaAsset::class);
    }

    public function hasSecurityFlags(): bool
    {
        return ! empty($this->security_flags);
    }

    public function isBlocked(): bool
    {
        return in_array($this->fetch_status, ['blocked_by_site', 'login_required', 'rate_limited', 'unreachable'], true);
    }
}
