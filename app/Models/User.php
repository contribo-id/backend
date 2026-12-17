<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    // role, suspended_at, dan consented_at sengaja tidak fillable agar tidak bisa diisi dari request.
    protected $fillable = ['github_id', 'github_login', 'name', 'email', 'avatar_url', 'cv_url', 'areas', 'level', 'profile_public'];

    protected $hidden = ['password', 'remember_token', 'github_token'];

    // Sama dengan default database, agar objek yang baru dibuat tidak bernilai null.
    protected $attributes = ['role' => 'user', 'level' => 'beginner', 'profile_public' => true];

    protected function casts(): array
    {
        return [
            'github_token' => 'encrypted',
            'areas' => 'array',
            'profile_public' => 'boolean',
            'consented_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isOnboarded(): bool
    {
        return $this->consented_at !== null && ! empty($this->areas);
    }

    public function maintainedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_maintainers');
    }

    public function followedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_follows')->withTimestamps();
    }

    public function claims(): HasMany
    {
        return $this->hasMany(IssueClaim::class);
    }

    public function pullRequests(): HasMany
    {
        return $this->hasMany(PullRequest::class, 'author_user_id');
    }

    public function badges(): HasMany
    {
        return $this->hasMany(UserBadge::class);
    }

    public function testimonials(): HasMany
    {
        return $this->hasMany(Testimonial::class);
    }
}
