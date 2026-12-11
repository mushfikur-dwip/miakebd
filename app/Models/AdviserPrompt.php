<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One version of the AI adviser's instructions (2026-12-06), stored once
 * and shared by every conversation that began with it.
 */
class AdviserPrompt extends Model
{
    public $timestamps = false;

    protected $table = 'adviser_prompts';

    protected $fillable = ['hash', 'text', 'created_at'];
}
