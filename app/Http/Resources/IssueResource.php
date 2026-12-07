<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Identitas pengklaim sengaja tidak dikirim ke publik. Butuh relasi project. */
class IssueResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'title' => $this->title,
            'state' => $this->state,
            'difficulty' => $this->difficulty,
            'good_first_issue' => $this->is_good_first,
            // Label area:* pada issue mengalahkan kategori project.
            'area' => $this->area ?? $this->project->category,
            'labels' => $this->labels ?? [],
            'url' => $this->url(),
            'is_claimed' => (bool) ($this->is_claimed ?? false),
            'project' => ['id' => $this->project->id, 'slug' => $this->project->slug, 'title' => $this->project->title, 'category' => $this->project->category],
            'updated_at' => $this->github_updated_at,
        ];
    }
}
