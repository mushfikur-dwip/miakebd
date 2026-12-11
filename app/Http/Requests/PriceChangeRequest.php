<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The one-click price change's form, for the preview and for the change itself.
 *
 * The limits are slips of the finger, not policy: nobody means to cut every
 * price by 95%, and 5000 typed for 50 should be stopped before it is shown.
 */
class PriceChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $percent  = $this->input('mode') === 'percent';
        $decrease = $this->input('direction') === 'decrease';
        $scope    = is_string($this->input('scope')) ? $this->input('scope') : '';
        $table    = ['category' => 'product_categories', 'brand' => 'product_brands'][$scope] ?? null;

        return [
            'direction'    => ['required', 'in:increase,decrease'],
            'mode'         => ['required', 'in:percent,fixed'],
            'amount'       => ['required', 'numeric', 'gt:0', 'max:' . ($percent ? ($decrease ? 90 : 500) : 1000000)],
            'round_to'     => ['required', 'integer', 'in:1,5,10'],
            'scope'        => ['required', 'in:all,category,brand'],
            'scope_id'     => $table ? ['required', 'integer', 'exists:' . $table . ',id'] : ['nullable'],
            'move_special' => ['nullable', 'boolean'],
        ];
    }
}
