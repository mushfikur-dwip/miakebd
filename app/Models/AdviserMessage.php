<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One message of a chat with the AI adviser (2026-12-06). `content` is the
 * JSON the model API was sent or gave, kept exactly: it is replayed on the
 * next request and must not be edited. `text` is what a person reads.
 */
class AdviserMessage extends Model
{
    public const TEXT    = 'text';
    public const TOOLS   = 'tools';
    public const RESULTS = 'results';
    public const ANSWER  = 'answer';

    public $timestamps = false;

    protected $table = 'adviser_messages';

    protected $fillable = [
        'conversation_id', 'role', 'kind', 'content', 'text', 'products',
        'input_tokens', 'output_tokens', 'cache_read', 'cache_write', 'cost_micro', 'ms', 'created_at',
    ];

    protected $casts = [
        'conversation_id' => 'integer',
        'input_tokens'    => 'integer',
        'output_tokens'   => 'integer',
        'cache_read'      => 'integer',
        'cache_write'     => 'integer',
        'cost_micro'      => 'integer',
        'ms'              => 'integer',
        'created_at'      => 'datetime',
    ];
}
