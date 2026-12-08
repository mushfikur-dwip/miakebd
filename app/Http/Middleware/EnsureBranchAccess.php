<?php

namespace App\Http\Middleware;

use App\Models\CashEntry;
use App\Models\Order;
use App\Models\Outlet;
use App\Support\BranchAccess;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps branch-scoped staff inside their branches on every admin request.
 *
 * The Employees page can limit an employee to one or more branches. The POS
 * and the cash page then list only those - but a list is not a lock: the same
 * token could post a sale, a cash movement, a stock count or a report query
 * for any other branch by id. So a request that names a branch - outlet_id,
 * from_outlet_id or to_outlet_id in the query or body, or a branch, till sale
 * or cash entry bound from the URL - is refused here with 403 when that branch
 * is outside the assignment, before validation and before any controller runs.
 *
 * A request that names no branch passes; the services scope those lists
 * themselves (see BranchAccess). Admins and employees with no assignment are
 * never restricted.
 */
class EnsureBranchAccess
{
    private const FIELDS = ['outlet_id', 'from_outlet_id', 'to_outlet_id'];

    /** Route models that belong to a branch: parameter name => [model, column]. */
    private const BOUND = [
        'outlet'    => [Outlet::class, 'id'],
        'order'     => [Order::class, 'outlet_id'],
        'cashEntry' => [CashEntry::class, 'outlet_id'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $access = BranchAccess::for($request->user())->remember($request);

        if ($access->restricted() && !$this->withinAssignment($request, $access)) {
            return response()->json([
                'status'  => false,
                'message' => trans('all.message.branch_not_allowed'),
            ], 403);
        }

        return $next($request);
    }

    private function withinAssignment(Request $request, BranchAccess $access): bool
    {
        foreach (self::FIELDS as $field) {
            if ($request->has($field) && !$access->allows($request->input($field))) {
                return false;
            }
        }

        $route = $request->route();
        if (!$route) {
            return true;
        }

        foreach (self::BOUND as $name => [$class, $column]) {
            $value = $route->parameter($name);
            if ($value === null) {
                continue;
            }

            // Bound already, or still the raw id when this runs before
            // SubstituteBindings. A missing row is left for the controller's 404.
            $model = $value instanceof Model ? $value : $class::find($value);
            if ($model && $model->{$column} !== null && !$access->allows($model->{$column})) {
                return false;
            }
        }

        return true;
    }
}
