<?php

namespace App\Http\Requests;

class SearchLogListRequest extends PaginateRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'guessed' => ['nullable', 'boolean'],
        ]);
    }
}
