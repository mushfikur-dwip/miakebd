<?php

namespace App\Services;

use App\Enums\Role as EnumRole;
use App\Http\Requests\PermissionRequest;
use App\Libraries\AppLibrary;
use App\Libraries\QueryExceptionLibrary;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionService
{

    /**
     * @throws Exception
     */
    public function permission(Role $role): object
    {
        try {
            $permissions     = Permission::get();
            $rolePermissions = Permission::join(
                "role_has_permissions",
                "role_has_permissions.permission_id",
                "=",
                "permissions.id"
            )->where("role_has_permissions.role_id", $role->id)->get()->pluck('name', 'id');
            return AppLibrary::permissionWithAccess($permissions, $rolePermissions);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(PermissionRequest $request, Role $role): Role
    {
        $this->assertMayEdit($request, $role);

        try {
            return $role->syncPermissions(Permission::whereIn('id', $request->get('permissions'))->get());
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * This screen's only gate is `settings`, and the sync above writes
     * whatever ids arrive onto whatever role the URL names. So a role made
     * for shop configuration could tick every box on ITS OWN role - holding
     * administrators_*, the reports and the cash screens from the next
     * request on - and could strip the owner's role of everything.
     *
     * A caller who is not an Admin may therefore not touch the Admin role or
     * a role they hold themselves, and may only pass on permissions they
     * already hold. Admin callers are unchanged.
     *
     * @throws Exception
     */
    private function assertMayEdit(PermissionRequest $request, Role $role): void
    {
        $caller = Auth::user();

        if (!$caller || $caller->hasRole(EnumRole::ADMIN)) {
            return;
        }

        $ownRole = $caller->roles->contains(fn($held) => (int) $held->id === (int) $role->id);
        if ((int) $role->id === EnumRole::ADMIN || $ownRole) {
            throw new Exception(trans('all.message.permission_denied'), 422);
        }

        $held = $caller->getAllPermissions()->pluck('id')->map(fn($id) => (int) $id)->all();
        foreach ((array) $request->get('permissions', []) as $id) {
            if (!in_array((int) $id, $held, true)) {
                throw new Exception(trans('all.message.permission_denied'), 422);
            }
        }
    }
}
