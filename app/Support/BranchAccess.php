<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which branches the signed-in staff member may work in.
 *
 * The Employees page assigns an employee one or more branches (outlet_user).
 * An employee with none, and anyone holding the Admin role, is unrestricted
 * and sees every branch as before. Everyone else gets only their branches:
 * the branch lists the POS and the cash page fill from, the stock, order and
 * report queries, and the "Sale By" picker. EnsureBranchAccess refuses any
 * admin request that names a branch outside the assignment, so the lists are
 * a convenience and the middleware is the lock.
 *
 * The middleware builds this once per request and keeps it on the request;
 * services read it through current(), so every query in one request agrees.
 * Outside an admin request (the storefront, a console command) current()
 * works it out from the signed-in user, which for a shopper or nobody means
 * unrestricted.
 */
final class BranchAccess
{
    /** @param int[]|null $ids null = unrestricted */
    private function __construct(private readonly ?array $ids)
    {
    }

    public static function for(?User $user): self
    {
        if (!$user || $user->roles->contains(fn($role) => (int) $role->id === Role::ADMIN)) {
            return new self(null);
        }

        $ids = $user->outlets()->pluck('outlets.id')->map(fn($id) => (int) $id)->values()->all();

        return new self($ids === [] ? null : $ids);
    }

    public static function unrestricted(): self
    {
        return new self(null);
    }

    public static function current(): self
    {
        $request = app()->bound('request') ? app('request') : null;
        $access  = $request?->attributes->get(self::class);

        return $access instanceof self ? $access : self::for(auth()->user());
    }

    /** Kept on the request by EnsureBranchAccess for the rest of that request. */
    public function remember($request): self
    {
        $request->attributes->set(self::class, $this);

        return $this;
    }

    public function restricted(): bool
    {
        return $this->ids !== null;
    }

    /** @return int[] the assigned branches; empty when unrestricted */
    public function ids(): array
    {
        return $this->ids ?? [];
    }

    /**
     * May this branch be named in a request? Blank names no branch and
     * passes; 0 (the unassigned stock pool) and anything not assigned does
     * not, once the staff member is restricted.
     */
    public function allows(mixed $outletId): bool
    {
        if ($this->ids === null || $outletId === null || $outletId === '') {
            return true;
        }

        return is_numeric($outletId) && in_array((int) $outletId, $this->ids, true);
    }

    /**
     * The branch a listing should answer for: the one asked for, or - when a
     * restricted staff member asked for none - their first branch, so a
     * company-wide figure never reaches them.
     */
    public function outletIdFor(mixed $requested): mixed
    {
        if ($this->ids === null || !blank($requested)) {
            return $requested;
        }

        return $this->ids[0];
    }

    /** Rows of the assigned branches only. */
    public function scope(Builder $query, string $column = 'outlet_id'): Builder
    {
        return $this->ids === null ? $query : $query->whereIn($column, $this->ids);
    }

    /** Rows of the assigned branches, or of no branch at all (website orders). */
    public function scopeOrNull(Builder $query, string $column = 'outlet_id'): Builder
    {
        if ($this->ids === null) {
            return $query;
        }

        return $query->where(fn($inner) => $inner->whereIn($column, $this->ids)->orWhereNull($column));
    }
}
