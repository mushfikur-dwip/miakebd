<?php

namespace App\Http\Requests;

use App\Models\OrderArea;
use Illuminate\Foundation\Http\FormRequest;

class OrderAreaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'country'       => ['required', 'string', 'max:900'],
            'state'         => ['required', 'string', 'max:900'],
            // The thanas this charge is limited to, comma-separated; empty =
            // the whole district. The column is a plain string.
            'city'          => ['nullable', 'string', 'max:250'],
            'shipping_cost' => ['required', 'string', 'max:900'],
            'status'        => ['required', 'numeric', 'max:24'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            // One area for the whole district, and any number limited to
            // some of its thanas - but no thana in two areas.
            $mine   = \App\Support\OrderTotals::areaThanas($this->city);
            $exists = OrderArea::where('country', $this->country)->where('state', $this->state)->whereNot('id', $this->route('orderArea.id'))->get()
                ->first(function (OrderArea $area) use ($mine) {
                    $theirs = \App\Support\OrderTotals::areaThanas($area->city);

                    return $mine === [] ? $theirs === [] : array_intersect($mine, $theirs) !== [];
                });
            if ($exists) {
                $validator->getMessageBag()->add('state', trans('all.message.country_exist'));
            }
        });
    }
}