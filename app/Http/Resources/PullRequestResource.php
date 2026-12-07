<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** PR untuk penulisnya sendiri dan maintainer. Butuh relasi project. */
class PullRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'project' => $this->project->slug,
            'number' => $this->number,
            'title' => $this->title,
            'url' => $this->url(),
            'author_login' => $this->author_login,
            'state' => $this->state,
            'review_state' => $this->review_state,
            'verification_status' => $this->verification_status,
            'quality_flags' => $this->quality_flags ?? [],
            'hidden' => $this->hidden_at !== null,
            'opened_at' => $this->opened_at,
            'merged_at' => $this->merged_at,
            'synced_at' => $this->github_updated_at,
            'waiting_hours' => $this->state === 'open' ? (int) $this->opened_at->diffInHours(now()) : null,
        ];
    }
}
