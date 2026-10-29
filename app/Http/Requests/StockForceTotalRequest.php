<?php

namespace App\Http\Requests;

use App\Enums\Status;
use App\Models\Outlet;
use App\Support\BranchAccess;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "Force total correction": the counted stock of one product, branch by
 * branch, which then becomes the stock on record - lower included.
 *
 * `totals` is a JSON list of {outlet_id, total}; outlet_id 0 is the
 * unassigned pool. Branches left out are not touched. outlet_id at the top
 * level is the branch whose cash PIN is typed, as on the "stock cannot be
 * zero" switch; a wrong try counts against that branch's lockout.
 *
 * Checked before the PIN is tried, so a typo in a count is never logged as a
 * PIN attempt.
 */
class StockForceTotalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_id'   => ['required', 'numeric', Rule::exists('products', 'id')],
            'variation_id' => ['nullable', 'numeric'],
            'outlet_id'    => [
                'required',
                'integer',
                Rule::exists('outlets', 'id')->where('status', Status::ACTIVE),
            ],
            'pin'          => ['required', 'string', 'max:8'],
            'totals'       => ['required', 'json'],
        ];
    }

    public function attributes(): array
    {
        return [
            'pin'       => 'PIN',
            'outlet_id' => 'branch',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $totals = json_decode($this->get('totals'), true);
            if (!is_array($totals) || !count($totals) || !array_is_list($totals)) {
                $validator->errors()->add('global', trans('all.message.stock_force_total_nothing'));
                return;
            }

            $seen = [];
            foreach ($totals as $line) {
                $total = is_array($line) ? ($line['total'] ?? null) : null;
                // A count of the shelf: a whole number, 0 or more.
                if ($total === null || !is_numeric($total) || (float) $total < 0 || floor((float) $total) != (float) $total) {
                    $validator->errors()->add('global', trans('all.message.stock_force_total_whole_number'));
                    return;
                }

                $outletId = (int) ($line['outlet_id'] ?? 0);
                // Two counts for one branch would leave it on whichever came last.
                if (isset($seen[$outletId])) {
                    $validator->errors()->add('global', trans('all.message.stock_force_total_branch_twice'));
                    return;
                }
                $seen[$outletId] = true;
            }

            // Any branch, active or not: a deactivated one still shows on the
            // stock page while it holds stock, and has to be correctable.
            $branches = array_filter(array_keys($seen));
            if ($branches && Outlet::whereIn('id', $branches)->count() !== count($branches)) {
                $validator->errors()->add('global', trans('all.message.stock_force_total_unknown_branch'));
                return;
            }

            // Staff assigned to particular branches may correct those only -
            // not another branch, and not the unassigned pool (0).
            $access = BranchAccess::current();
            foreach (array_keys($seen) as $outletId) {
                if (!$access->allows($outletId)) {
                    $validator->errors()->add('global', trans('all.message.branch_not_allowed'));
                    return;
                }
            }
        });
    }
}
