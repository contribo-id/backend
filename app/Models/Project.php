<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'contribution_steps' => 'array',
            'is_active' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    /** Semua project dilayani satu installation GitHub App (GITHUB_APP_INSTALLATION_ID di .env). */
    public function githubInstallationId(): ?int
    {
        $installationId = config('services.github_app.installation_id');

        return $installationId ? (int) $installationId : null;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function tags(): HasMany
    {
        return $this->hasMany(ProjectTag::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function pullRequests(): HasMany
    {
        return $this->hasMany(PullRequest::class);
    }

    public function maintainers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_maintainers')->withPivot('mentoring_hours', 'office_hours');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_members');
    }

    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_follows')->withTimestamps();
    }

    public function isMaintainer(User $user): bool
    {
        return $this->maintainers()->whereKey($user->id)->exists();
    }

    /** Maintainer, anggota tim, dan admin boleh mengelola kanban. */
    public function isTeam(User $user): bool
    {
        return $user->isAdmin() || $this->isMaintainer($user) || $this->members()->whereKey($user->id)->exists();
    }

    public function steps(): array
    {
        return $this->contribution_steps ?: config('contribo.default_contribution_steps');
    }

    public function repoUrl(): string
    {
        return "https://github.com/{$this->full_name}";
    }
}
