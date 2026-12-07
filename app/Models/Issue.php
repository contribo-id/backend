<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Issue extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['labels' => 'array', 'is_good_first' => 'boolean', 'github_updated_at' => 'datetime'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(IssueClaim::class);
    }

    public function url(): string
    {
        return $this->project->repoUrl()."/issues/{$this->number}";
    }
}
