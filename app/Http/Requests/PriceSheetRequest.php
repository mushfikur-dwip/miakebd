<?php

namespace App\Http\Requests;

use App\Models\Campaign;
use Illuminate\Foundation\Http\FormRequest;

/** The Price Sheet's list: which products, and whose special price fills the box. */
class PriceSheetRequest extends FormRequest
{
    /**
     * A campaign's prices belong to whoever may edit campaigns. The page's own
     * permission (price-sheet) is the controller's; this is the extra right
     * the campaign switch asks for.
     */
    public function authorize(): bool
    {
        return !$this->filled('campaign_id') || (bool) $this->user()?->checkPermissionTo('campaigns_edit');
    }

    public function rules(): array
    {
        return [
            'paginate'            => ['nullable', 'in:0,1'],
            'page'                => ['nullable', 'integer', 'min:1'],
            'per_page'            => ['nullable', 'integer', 'min:1', 'max:' . PaginateRequest::ADMIN_ALL],
            'search'              => ['nullable', 'string', 'max:100'],
            'product_category_id' => ['nullable', 'integer'],
            'product_brand_id'    => ['nullable', 'integer'],
            'only_special'        => ['nullable', 'in:0,1'],
            'campaign_id'         => ['nullable', 'integer', 'exists:campaigns,id'],
        ];
    }

    /** The campaign the box is for; null means the whole shop. */
    public function campaign(): ?Campaign
    {
        return $this->filled('campaign_id') ? Campaign::find((int) $this->input('campaign_id')) : null;
    }
}
