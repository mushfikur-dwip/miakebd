<?php

namespace App\Http\Controllers\Admin;

use Exception;
use App\Services\OrderService;
use App\Services\CustomerService;
use App\Http\Requests\PosCustomerRequest;
use App\Enums\Status;
use App\Models\Outlet;
use App\Models\User;
use App\Http\Requests\PosOrderRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\OrderDetailsResource;
use App\Services\CashLedgerService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Routing\Controllers\HasMiddleware;


class PosController extends AdminController implements HasMiddleware
{
    private OrderService $orderService;
    private CustomerService $customerService;

    public function __construct(OrderService $order,CustomerService $customerService)
    {
        parent::__construct();
        $this->orderService = $order;
        $this->customerService = $customerService;
    }

    public static function middleware(): array
    {
        return [
            new Middleware('permission:pos', only: ['store', 'storeCustomer', 'employees', 'summary']),
        ];
    }

    public function store(PosOrderRequest $request): \Illuminate\Http\Response | OrderDetailsResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory
    {
        try {
            return new OrderDetailsResource($this->orderService->posOrderStore($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * The "Sale By" picker: active employees, by name, each with the branches
     * they are assigned to (none = every branch). With ?outlet_id= only the
     * people who work at that branch; for staff limited to branches, only the
     * people of those branches. Employees kept only for sales tracking (no
     * sign-in) are listed too - that is what they are for.
     *
     * Its own endpoint because the Employees page needs the employees
     * permission, which a cashier usually does not have.
     */
    public function employees(Request $request)
    {
        $branches = $request->filled('outlet_id')
            ? [(int) $request->get('outlet_id')]
            : BranchAccess::current()->ids();

        $employees = User::employees()
            ->where('status', Status::ACTIVE)
            ->worksAt($branches)
            ->with('outlets:outlets.id')
            ->orderBy('name')
            ->get(['id', 'name']);

        return response(['data' => $employees->map(fn(User $user) => [
            'id'         => $user->id,
            'name'       => $user->name,
            'outlet_ids' => $user->outlets->pluck('id')->map(fn($id) => (int) $id)->values()->all(),
        ])->values()]);
    }

    /**
     * Today at one branch, for the strip under the till's branch picker: how
     * many sales so far and, for someone allowed to see balances, how much by
     * payment method. Cashiers get the count alone, so a blind cash count on
     * the Cash Calculation page stays blind. The branch middleware has already
     * refused a branch outside the caller's assignment.
     */
    public function summary(Request $request)
    {
        $outlet = Outlet::where('status', Status::ACTIVE)->find((int) $request->get('outlet_id'));
        if (!$outlet) {
            return response(['status' => false, 'message' => trans('validation.exists', ['attribute' => 'branch'])], 422);
        }

        $ledger = app(CashLedgerService::class);
        $day    = $ledger->sales($outlet, today())['day'];
        $full   = $ledger->canSeeBalance();

        return response(['data' => [
            'outlet'         => ['id' => $outlet->id, 'name' => $outlet->name],
            'date'           => today()->format('Y-m-d'),
            'count'          => (int) $day['count'],
            'can_see_totals' => $full,
            'total'          => $full ? $day['total'] : null,
            'methods'        => $full ? $day['methods'] : null,
        ]]);
    }

    public function storeCustomer(PosCustomerRequest $request
    ): \Illuminate\Http\Response|CustomerResource|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Routing\ResponseFactory {
        try {
            $customer = $this->customerService->storePosCustomer($request);
            return new CustomerResource($customer);
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
