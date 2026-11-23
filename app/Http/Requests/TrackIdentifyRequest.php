<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The anonymous events a visitor reported before saying who they were - see
 * App\Support\AnonymousEventHold. Ids only, in the shape TrackEventRequest
 * accepts them; the customer is whoever the request is signed in as.
 */
class TrackIdentifyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'event_ids'   => ['required', 'array', 'min:1', 'max:20'],
            'event_ids.*' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
        ];
    }
}
