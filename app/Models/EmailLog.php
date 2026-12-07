<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmailLog extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['sent_at' => 'datetime'];
}
