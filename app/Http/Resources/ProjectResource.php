<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Ringkasan project untuk daftar katalog. Butuh relasi tags dan withCount issue. */
class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'summary' => $this->summary,
            'category' => $this->category,
            'difficulty' => $this->difficulty,
            'tech_stack' => $this->tags->pluck('name'),
            'estimated_effort_hours' => $this->estimated_effort_hours,
            'open_issue_count' => $this->open_issue_count ?? 0,
            'good_first_issue_count' => $this->good_first_issue_count ?? 0,
            'links' => [
                'repository' => $this->repoUrl(),
                'organization' => 'https://github.com/'.explode('/', $this->full_name)[0],
                'issues' => $this->repoUrl().'/issues',
                'good_first_issues' => $this->repoUrl().'/contribute',
                'contributing' => $this->contributing_url,
            ],
        ];
    }
}
