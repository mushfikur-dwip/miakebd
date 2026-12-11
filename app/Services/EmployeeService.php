<?php

namespace App\Services;

use Exception;
use App\Enums\Ask;
use App\Models\User;
use App\Enums\Role as EnumRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Http\Requests\EmployeeRequest;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\ChangeImageRequest;
use App\Http\Requests\UserChangePasswordRequest;
use App\Libraries\QueryExceptionLibrary;
use App\Support\BranchAccess;
use App\Support\CustomerPhoto;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;


class EmployeeService
{
    public $user;
    public $phoneFilter = ['phone'];
    public $roleFilter = ['role_id'];
    public $userFilter = ['name', 'email', 'username', 'status', 'phone'];
    public $blockRoles = [EnumRole::ADMIN, EnumRole::CUSTOMER];


    /**
     * @throws Exception
     */
    public function list(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            return User::with('media', 'addresses', 'roles', 'outlets')->withSalesTotals($request->get('from_date'), $request->get('to_date'))->where(
                function ($query) use ($requests) {
                    $query->whereHas('roles', function ($query) {
                        $query->where('id', '!=', EnumRole::ADMIN);
                        $query->where('id', '!=', EnumRole::CUSTOMER);
                    });
                    foreach ($requests as $key => $request) {
                        if (in_array($key, $this->roleFilter)) {
                            $query->whereHas('roles', function ($query) use ($request, $key) {
                                $query->where('id', '=', $request);
                            });
                        }
                        if (in_array($key, $this->userFilter)) {
                            if ($key == 'phone') {
                                $query->whereRaw("CONCAT(country_code, phone) LIKE ?", ["%{$request}%"]);
                            } else {
                                $query->where($key, 'like', '%' . $request . '%');
                            }
                        }
                    }
                }
            )->orderBy($orderColumn, $orderType)->$method(
                $methodValue
            );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    public function store(EmployeeRequest $request)
    {
        // Checked before the try block: throwing inside it would run the
        // catch, whose DB::rollBack() unwinds the caller's own transaction.
        $this->assertMayAssign($request);

        try {
            if (!in_array($request->role_id, $this->blockRoles)) {
                DB::transaction(function () use ($request) {
                    $this->user = User::create([
                        'name'              => $request->name,
                        'email'             => $request->email,
                        'phone'             => $request->phone,
                        'username'          => $this->username($request->email),
                        // An employee kept only to be credited with sales has no
                        // sign-in: can_login off, and a password nobody knows.
                        // See LoginController and EnsureUserIsActive.
                        'password'          => bcrypt($request->password ?: Str::random(40)),
                        'status'            => $request->status,
                        'email_verified_at' => now(),
                        'country_code'      => $request->country_code,
                        'is_guest'          => Ask::NO,
                        'can_login'         => $request->has('can_login') ? $request->boolean('can_login') : true,
                    ]);

                    $this->user->assignRole($request->role_id);
                    // The branches this employee may work in; none = every
                    // branch (see App\Support\BranchAccess).
                    $this->user->outlets()->sync($this->outletIds($request));
                });
                return $this->user;
            } else {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(EmployeeRequest $request, User $employee)
    {
        $this->assertMayTouch($employee);
        $this->assertMayAssign($request, $employee);

        try {
            if (!in_array($request->role_id, $this->blockRoles) && !in_array(
                optional($employee->roles[0])->id,
                $this->blockRoles
            )) {
                DB::transaction(function () use ($employee, $request) {
                    $this->user               = $employee;
                    $this->user->name         = $request->name;
                    $this->user->email        = $request->email;
                    $this->user->phone        = $request->phone;
                    $this->user->status       = $request->status;
                    $this->user->country_code = $request->country_code;
                    if ($request->password) {
                        $this->user->password = Hash::make($request->password);
                    }
                    // Only when the form sent them: an older client that knows
                    // nothing of branch access must not reset it.
                    if ($request->has('can_login')) {
                        $this->user->can_login = $request->boolean('can_login');
                    }
                    $this->user->save();
                    if ($request->has('outlet_ids')) {
                        $this->user->outlets()->sync($this->outletIds($request));
                    }
                    // Sign-in withdrawn: a tab already open loses its token now,
                    // not whenever it next happens to be checked.
                    if (!$this->user->can_login) {
                        $this->user->tokens()->delete();
                    }
                });
                $this->user->syncRoles($request->role_id);
                return $this->user;
            } else {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function show(User $employee, ?string $from = null, ?string $to = null): User
    {
        try {
            if (!in_array(optional($employee->roles[0])->id, $this->blockRoles)) {
                return $employee->loadSalesTotals($from, $to);
            } else {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */

    public function destroy(User $employee)
    {
        // Before the try block, like assertMayAssign(): throwing inside it
        // would run the catch, whose DB::rollBack() unwinds the caller's own
        // transaction.
        $this->assertMayTouch($employee);

        try {
            if (!in_array(optional($employee->roles[0])->id, $this->blockRoles)) {
                if ($employee->hasRole(optional($employee->roles[0])->id)) {
                    DB::transaction(function () use ($employee) {
                        $employee->addresses()->delete();
                        $employee->delete();
                    });
                } else {
                    throw new Exception(trans('all.message.permission_denied'), 422);
                }
            } else {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            DB::rollBack();
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    private function username($email): string
    {
        $emails = explode('@', $email);
        return $emails[0] . mt_rand();
    }

    /**
     * What a staff member who is not an Admin may hand out on the Employees
     * page. Until this existed, employees_edit meant "any non-admin row, any
     * role, any branches": a branch manager could PATCH their own row into a
     * higher role and send outlet_ids: [], which BranchAccess reads as every
     * branch - the very limit EnsureBranchAccess exists to impose (and
     * outlet_ids is not one of its FIELDS, so it never saw the write).
     *
     * Admins, and anyone unrestricted by branch, keep exactly the freedom
     * they had.
     *
     * @throws Exception
     */
    private function assertMayAssign(EmployeeRequest $request, ?User $employee = null): void
    {
        $caller = Auth::user();

        if (!$caller || $caller->hasRole(EnumRole::ADMIN)) {
            return;
        }

        // A role may only be granted when the caller already holds everything
        // it carries. Otherwise the Employees page is a promotion button.
        $granted = Role::find($request->role_id);
        if (!$granted || $granted->permissions->pluck('name')
                ->diff($caller->getAllPermissions()->pluck('name'))->isNotEmpty()) {
            throw new Exception(trans('all.message.permission_denied'), 422);
        }

        // Nobody re-roles or re-branches their own account.
        if ($employee && (int) $employee->id === (int) $caller->id) {
            if ((int) $request->role_id !== (int) optional($employee->roles->first())->id
                || $request->has('outlet_ids')) {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        }

        $access = BranchAccess::current();
        if (!$access->restricted()) {
            return;
        }

        // An update that does not mention outlet_ids leaves the assignment
        // alone (an older admin bundle sends none), so there is nothing to
        // check. Everything else must name branches, all of them the
        // caller's own: an empty list would hand out every branch.
        if ($employee && !$request->has('outlet_ids')) {
            return;
        }

        $ids = $this->outletIds($request);
        if ($ids === []) {
            throw new Exception(trans('all.message.permission_denied'), 422);
        }
        foreach ($ids as $id) {
            if (!$access->allows($id)) {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        }
    }

    /**
     * WHO a staff member who is not an Admin may aim an employee write at.
     * assertMayAssign() guards what a write hands OUT; nothing guarded the row
     * it lands on, so employees_edit reached every non-admin row in the shop:
     * a branch manager could reset the password of a cashier in a branch they
     * may not even book a sale in, or of a colleague whose role carries
     * permissions they do not hold, and then sign in as them. Delete and the
     * photo were open the same way.
     *
     * Admins keep exactly the freedom they had, and so does a manager with no
     * branch assignment, who is not branch-limited at all (BranchAccess).
     * One's own row always passes: the profile screen is a different endpoint,
     * and assertMayAssign() already forbids re-roling or re-branching it.
     *
     * @throws Exception
     */
    private function assertMayTouch(User $employee): void
    {
        $caller = Auth::user();

        if (!$caller || $caller->hasRole(EnumRole::ADMIN) || (int) $employee->id === (int) $caller->id) {
            return;
        }

        // Upwards: the role the target already wears must carry nothing the
        // caller lacks - the same subset rule assertMayAssign() applies to the
        // role being granted.
        $held = Role::find(optional($employee->roles->first())->id);
        if ($held && $held->permissions->pluck('name')
                ->diff($caller->getAllPermissions()->pluck('name'))->isNotEmpty()) {
            throw new Exception(trans('all.message.permission_denied'), 422);
        }

        // Across: a branch-restricted caller only reaches colleagues who work
        // in one of their own branches. A target with no branch at all works
        // in every branch, which is more than the caller has, so it shares
        // none of theirs and is refused too.
        $access = BranchAccess::current();
        if (!$access->restricted()) {
            return;
        }

        $shared = $employee->outlets()->pluck('outlets.id')
            ->map(fn($id) => (int) $id)
            ->intersect($access->ids());

        if ($shared->isEmpty()) {
            throw new Exception(trans('all.message.permission_denied'), 422);
        }
    }

    /** The branch ids the form sent, cleaned; empty means every branch. */
    private function outletIds(EmployeeRequest $request): array
    {
        return collect($request->input('outlet_ids', []))
            ->map(fn($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @throws Exception
     */
    public function changePassword(UserChangePasswordRequest $request, User $employee): User
    {
        $this->assertMayTouch($employee);

        try {
            if (!in_array(optional($employee->roles[0])->id, $this->blockRoles)) {
                $employee->password = Hash::make($request->password);
                $employee->save();
                // A reset that leaves the old sessions working cuts nothing
                // off; update() already revokes on the can_login path.
                $employee->tokens()->delete();
                return $employee;
            } else {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function changeImage(ChangeImageRequest $request, User $employee): User
    {
        $this->assertMayTouch($employee);

        try {
            if (!in_array(optional($employee->roles[0])->id, $this->blockRoles)) {
                // As CustomerService::changeImage.
                if ($request->image) {
                    CustomerPhoto::replace($employee, $request->file('image'), 'profile');
                }
                return $employee;
            } else {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
