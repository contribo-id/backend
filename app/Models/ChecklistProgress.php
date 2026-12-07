<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ChecklistProgress extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $table = 'checklist_progress';

    protected $casts = ['completed_steps' => 'array'];
}
