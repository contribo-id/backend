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

    /**
     * Installation GitHub App yang melayani repo ini: milik pemilik repo bila sudah dipasang
     * (kolom github_installation_id), selain itu installation org default (GITHUB_APP_INSTALLATION_ID).
     */
    public function githubInstallationId(): ?int
    {
        if ($this->github_installation_id) {
            return (int) $this->github_installation_id;
        }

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
