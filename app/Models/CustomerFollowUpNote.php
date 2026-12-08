<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One staff note against a customer - a call made, a WhatsApp sent, a promise to follow up. */
class CustomerFollowUpNote extends Model
{
    protected $table = 'customer_follow_up_notes';

    protected $fillable = ['user_id', 'author_id', 'channel', 'note'];

    protected $casts = [
        'user_id'   => 'integer',
        'author_id' => 'integer',
        'channel'   => 'integer',
        'note'      => 'string',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
