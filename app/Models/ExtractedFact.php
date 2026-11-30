<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExtractedFact extends Model
{
    use HasFactory;

    protected $fillable = [
        'project_id',
        'project_source_id',
        'fact_key',
        'fact_value',
        'normalized_value',
        'structured_value',
        'source_label',
        'source_quote',
        'confidence',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'structured_value' => 'array',
            'confidence' => 'float',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(ProjectSource::class, 'project_source_id');
    }
}
