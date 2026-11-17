<?php

namespace App\Http\Requests;

use App\Models\Campaign;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The Price Sheet's typed boxes.
 *
 * Only the envelope is validated here. Each price is judged on its own row by
 * PriceSheetService, so that one bad price does not throw away the good ones
 * sent with it.
 */
class SpecialPriceRequest extends FormRequest
{
    /** Writing a campaign's prices needs the right to edit campaigns, on top of the page's own permission. */
    public function authorize(): bool
    {
        return !$this->filled('campaign_id') || (bool) $this->user()?->checkPermissionTo('campaigns_edit');
    }

    public function rules(): array
    {
        return [
            'campaign_id'          => ['nullable', 'integer', 'exists:campaigns,id'],
            'rows'                 => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*.product_id'    => ['required', 'integer'],
            // `present`: an empty box clears the price, so a row that simply
            // forgot the key must not be read as an empty box.
            'rows.*.special_price' => ['present', 'nullable'],
        ];
    }

    /** The campaign the boxes are for; null means the whole shop. */
    public function campaign(): ?Campaign
    {
        return $this->filled('campaign_id') ? Campaign::find((int) $this->input('campaign_id')) : null;
    }
}
