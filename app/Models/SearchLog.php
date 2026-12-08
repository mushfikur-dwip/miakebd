<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One distinct storefront search term - keyed by its normalized spelling -
 * and how it has fared: how many times it was searched, how many products it
 * last found, and whether the Bangla/Banglish engine (App\Enums\SearchMatch)
 * had to guess. Written and pruned by SearchLogService; read by the admin
 * Customer Searches page (Task 10).
 */
class SearchLog extends Model
{
    protected $fillable = ['term', 'normalized', 'searches', 'results', 'match', 'last_searched_at'];

    protected $casts = [
        'searches'         => 'integer',
        'results'          => 'integer',
        'last_searched_at' => 'datetime',
    ];
}
