<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One chat with the AI adviser (2026-12-06). `visitor` is a random token
 * the browser holds, never a name or a phone. The model, the instructions
 * (prompt_id), the engine and the key it began with are fixed for its
 * whole life: AdviserBrain::fits() decides whether it may be continued.
 */
class AdviserConversation extends Model
{
    protected $table = 'adviser_conversations';

    protected $fillable = [
        'token', 'visitor', 'user_id', 'locale', 'model', 'engine', 'key_epoch', 'prompt_id',
        'customer_messages', 'pending', 'seen', 'cost_micro', 'is_test', 'flags', 'first_question',
        'closed_at', 'last_at',
    ];

    protected $casts = [
        'user_id'           => 'integer',
        'key_epoch'         => 'integer',
        'prompt_id'         => 'integer',
        'customer_messages' => 'integer',
        'pending'           => 'integer',
        'seen'              => 'array',
        'cost_micro'        => 'integer',
        'is_test'           => 'boolean',
        'closed_at'         => 'datetime',
        'last_at'           => 'datetime',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(AdviserMessage::class, 'conversation_id')->orderBy('id');
    }

    public function prompt(): BelongsTo
    {
        return $this->belongsTo(AdviserPrompt::class, 'prompt_id');
    }
}
