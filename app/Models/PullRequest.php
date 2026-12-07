<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PullRequest extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'quality_flags' => 'array',
        'review_state_at' => 'datetime',
        'first_review_at' => 'datetime',
        'verified_at' => 'datetime',
        'hidden_at' => 'datetime',
        'files_analyzed_at' => 'datetime',
        'opened_at' => 'datetime',
        'merged_at' => 'datetime',
        'github_updated_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'valid_by');
    }

    public function url(): string
    {
        return $this->project->repoUrl()."/pull/{$this->number}";
    }
}
