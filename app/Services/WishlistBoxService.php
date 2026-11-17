<?php

namespace App\Services;

use App\Enums\Role as EnumRole;
use App\Models\ManualWish;
use App\Models\Product;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Wishlist Box (2026-11-16): what customers want, in one list.
 *
 * Two sources, never mixed in the database: the hearts customers pressed on
 * the website (`wishlists`) and the wishes staff note down by hand
 * (`manual_wishes`). They are read separately and merged here rather than
 * with a SQL UNION - the two tables were created years apart, and a UNION of
 * text columns with different collations is refused by MySQL outright.
 */
class WishlistBoxService
{
    /**
     * One page of wishes, newest first, across both sources.
     *
     * Each source is asked for the newest (page x per_page) rows it has;
     * merged and cut, that is always enough to fill the page.
     *
     * @param  array $filters  paginate, page, per_page, search, source (WishlistBoxRequest).
     */
    public function list(array $filters): LengthAwarePaginator
    {
        $page    = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, (int) ($filters['per_page'] ?? 10));
        $source  = $filters['source'] ?? 'all';
        $search  = trim((string) ($filters['search'] ?? ''));
        $take    = $page * $perPage;

        $hearts = $source === 'staff' ? null : $this->hearts($search);
        $notes  = $source === 'website' ? null : $this->notes($search);

        $total = ($hearts ? (clone $hearts)->count() : 0) + ($notes ? (clone $notes)->count() : 0);

        $rows = collect();

        if ($hearts) {
            $rows = $rows->concat(
                $hearts->orderByDesc('w.created_at')->orderByDesc('w.id')->limit($take)->get()
                    ->map(fn ($row) => $this->row('website', $row))
            );
        }

        if ($notes) {
            $rows = $rows->concat(
                $notes->orderByDesc('m.created_at')->orderByDesc('m.id')->limit($take)->get()
                    ->map(fn ($row) => $this->row('staff', $row))
            );
        }

        $rows = $rows
            ->sort(fn (array $a, array $b) => [$b['created_at'], $b['source'], $b['id']] <=> [$a['created_at'], $a['source'], $a['id']])
            ->slice(($page - 1) * $perPage, $perPage)
            ->values();

        return new LengthAwarePaginator($rows, $total, $perPage, $page, [
            'path'  => request()->url(),
            'query' => request()->query(),
        ]);
    }

    /**
     * Notes a wish by hand.
     *
     * A customer or product picked from the list is stored with its id and
     * its name as it is today; one typed by hand is stored as the name alone.
     *
     * @param  array $data  The validated form (ManualWishRequest).
     */
    public function store(array $data, ?User $by): array
    {
        $customer = !empty($data['user_id']) ? User::find((int) $data['user_id']) : null;
        $product  = !empty($data['product_id']) ? Product::find((int) $data['product_id']) : null;

        $wish = ManualWish::create([
            'user_id'        => $customer?->id,
            'customer_name'  => $customer ? $customer->name : $data['customer_name'],
            'customer_phone' => $customer
                ? (self::phone($customer->country_code, $customer->phone) ?: null)
                : ($data['customer_phone'] ?? null),
            'product_id'     => $product?->id,
            'product_name'   => $product ? $product->name : $data['product_name'],
            'note'           => $data['note'] ?? null,
            'created_by'     => $by?->id,
        ]);

        return $this->row('staff', (object) [
            'row_id'         => $wish->id,
            'customer_id'    => $wish->user_id,
            'customer_name'  => $wish->customer_name,
            'customer_code'  => null,
            'customer_phone' => $wish->customer_phone,
            'product_id'     => $wish->product_id,
            'product_name'   => $wish->product_name,
            'note'           => $wish->note,
            'added_by'       => $by?->name,
            'created_at'     => $wish->created_at?->format('Y-m-d H:i:s'),
        ]);
    }

    public function destroy(ManualWish $wish): void
    {
        $wish->delete();
    }

    /** Up to ten customers whose name or number matches, for the add form. */
    public function customers(string $search): Collection
    {
        $search = trim($search);

        if (mb_strlen($search) < 2) {
            return collect();
        }

        $like   = self::like($search);
        $phones = self::phoneForms($search);

        return User::role(EnumRole::CUSTOMER)
            ->where(function ($query) use ($like, $phones) {
                $query->where('name', 'like', $like);

                foreach ($phones as $phone) {
                    $query->orWhere('phone', 'like', self::like($phone));
                }
            })
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name', 'phone', 'country_code'])
            ->map(fn (User $user) => [
                'id'    => $user->id,
                'name'  => $user->name,
                'phone' => self::phone($user->country_code, $user->phone),
            ]);
    }

    /** Up to ten products whose name or SKU matches, for the add form. */
    public function products(string $search): Collection
    {
        $search = trim($search);

        if (mb_strlen($search) < 2) {
            return collect();
        }

        $like = self::like($search);

        return Product::where(function ($query) use ($like) {
            $query->where('name', 'like', $like)->orWhere('sku', 'like', $like);
        })
            ->orderBy('name')
            ->limit(10)
            ->get(['id', 'name', 'sku'])
            ->map(fn (Product $product) => ['id' => $product->id, 'name' => $product->name, 'sku' => $product->sku]);
    }

    /**
     * What customers saved on the website. A heart for a product that has
     * been deleted, or from a customer who has, is nothing to act on.
     */
    private function hearts(string $search)
    {
        return DB::table('wishlists as w')
            ->join('users as u', 'u.id', '=', 'w.user_id')
            ->join('products as p', 'p.id', '=', 'w.product_id')
            ->whereNull('u.deleted_at')
            ->whereNull('p.deleted_at')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('u.name', 'like', self::like($search))
                        ->orWhere('p.name', 'like', self::like($search));

                    foreach (self::phoneForms($search) as $phone) {
                        $query->orWhere('u.phone', 'like', self::like($phone));
                    }
                });
            })
            ->select([
                'w.id as row_id', 'w.user_id as customer_id', 'u.name as customer_name',
                'u.country_code as customer_code', 'u.phone as customer_phone',
                'w.product_id', 'p.name as product_name', 'w.created_at',
            ]);
    }

    /** What staff typed in. */
    private function notes(string $search)
    {
        return DB::table('manual_wishes as m')
            ->leftJoin('users as s', 's.id', '=', 'm.created_by')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('m.customer_name', 'like', self::like($search))
                        ->orWhere('m.product_name', 'like', self::like($search));

                    foreach (self::phoneForms($search) as $phone) {
                        $query->orWhere('m.customer_phone', 'like', self::like($phone));
                    }
                });
            })
            ->select([
                'm.id as row_id', 'm.user_id as customer_id', 'm.customer_name', 'm.customer_phone',
                'm.product_id', 'm.product_name', 'm.note', 's.name as added_by', 'm.created_at',
            ]);
    }

    /** One wish in the shape the page lists, whichever table it came from. */
    private function row(string $source, object $row): array
    {
        return [
            'id'             => (int) $row->row_id,
            'source'         => $source,
            'customer_id'    => $row->customer_id === null ? null : (int) $row->customer_id,
            'customer_name'  => $row->customer_name,
            'customer_phone' => self::phone($row->customer_code ?? null, $row->customer_phone),
            'product_id'     => $row->product_id === null ? null : (int) $row->product_id,
            'product_name'   => $row->product_name,
            'note'           => $row->note ?? null,
            'added_by'       => $row->added_by ?? null,
            'created_at'     => (string) ($row->created_at ?? ''),
        ];
    }

    private static function phone(?string $code, ?string $number): string
    {
        return trim((string) $code . (string) $number);
    }

    /**
     * The ways a typed number may be stored. Accounts keep "1711111111"
     * beside a "+880"; people say and type "01711111111".
     *
     * @return string[]  Nothing for a search that is not a number.
     */
    private static function phoneForms(string $search): array
    {
        if (!preg_match('/^[\d\s+\-]+$/', $search)) {
            return [];
        }

        $digits = preg_replace('/\D/', '', $search);
        $forms  = [$digits, ltrim($digits, '0')];

        if (str_starts_with($digits, '880')) {
            $forms[] = substr($digits, 3);
        }

        return array_values(array_unique(array_filter($forms, fn ($form) => strlen($form) >= 3)));
    }

    private static function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }
}
