<?php

namespace App\Http\Requests;

use App\Enums\FollowUpGroup;
use App\Enums\FollowUpSort;
use Illuminate\Validation\Rule;

class CustomerFollowUpListRequest extends PaginateRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'group'  => ['required', Rule::in(FollowUpGroup::ALL)],
            'search' => ['nullable', 'string', 'max:100'],
            'sort'   => ['nullable', Rule::in(FollowUpSort::ALL)],
        ]);
    }
}
