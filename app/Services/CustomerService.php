<?php

namespace App\Services;

use Exception;
use App\Enums\Ask;
use App\Enums\Status;
use App\Models\Transaction;
use App\Models\User;
use App\Enums\Role as EnumRole;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use App\Http\Requests\CustomerRequest;
use App\Events\SendPosCustomerSms;
use App\Http\Requests\PosCustomerRequest;
use App\Libraries\AppLibrary;
use Illuminate\Support\Str;
use App\Http\Requests\PaginateRequest;
use App\Http\Requests\ChangeImageRequest;
use App\Http\Requests\UserChangePasswordRequest;
use App\Libraries\QueryExceptionLibrary;
use App\Support\CustomerPhoto;


class CustomerService
{
    public object $user;
    public array $phoneFilter = ['phone'];
    public array $roleFilter = ['role_id'];
    public array $userFilter = ['name', 'email', 'username', 'status', 'phone'];
    public array $blockRoles = [EnumRole::ADMIN];

    /**
     * Only a plain customer may be managed from the Customers page.
     *
     * Every endpoint here takes any user id, and the old check compared a
     * constant against a constant - always true - so a staff member with
     * nothing but the customers permission could set a new password on the
     * Admin account and sign in as the owner. The TARGET's roles decide now:
     * exactly the Customer role, nothing else. Called before each method's
     * try block, so the refusal is a plain 422 and never a rolled-back write.
     *
     * @throws Exception 422 permission denied
     */
    private function assertPlainCustomer(User $user): void
    {
        $roles = $user->roles->pluck('id')->map(fn($id) => (int) $id)->unique()->values()->all();

        if ($roles !== [EnumRole::CUSTOMER]) {
            throw new Exception(trans('all.message.permission_denied'), 422);
        }
    }


    /**
     * @throws Exception
     */
    public function list(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = in_array($request->get('order_column'), ['id', 'name', 'email', 'phone', 'status', 'created_at'], true)
                ? $request->get('order_column')
                : 'id';
            $orderType   = $request->get('order_type') === 'asc' ? 'asc' : 'desc';

            return User::with('media', 'addresses')
                ->role(EnumRole::CUSTOMER)
                // The page's Purchases column: the same rule the follow-up
                // page counts by (Order::scopePurchase), counted per row here.
                ->withCount(['orders as purchases_count' => fn($query) => $query->purchase()])
                ->where(function ($query) use ($requests) {
                    foreach ($requests as $key => $value) {
                        // An empty search box is no filter; `like '%%'` on every
                        // column was harmless but needless work.
                        if (!in_array($key, $this->userFilter) || blank($value)) {
                            continue;
                        }
                        if ($key == 'phone') {
                            $query->whereRaw("CONCAT(country_code, phone) LIKE ?", ["%{$value}%"]);
                        } elseif ($key == 'status') {
                            // A status is a code, not text to search in.
                            $query->where('status', (int) $value);
                        } else {
                            $query->where($key, 'like', '%' . $value . '%');
                        }
                    }
                })
                ->orderBy($orderColumn, $orderType)
                ->$method($methodValue);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function store(CustomerRequest $request)
    {
        try {
            DB::transaction(function () use ($request) {
                // Most customers have no email (CustomerRequest asks for an
                // email or a phone): the username then comes from the name,
                // as the storefront's own signup does.
                $this->user = User::create([
                    'name'              => $request->name,
                    'email'             => $request->email ?: null,
                    'phone'             => $request->phone,
                    'username'          => $request->email ? $this->username($request->email) : AppLibrary::username($request->name),
                    'password'          => bcrypt($request->password),
                    'email_verified_at' => now(),
                    'status'            => $request->status,
                    'country_code'      => $request->country_code,
                    'is_guest'          => Ask::NO,
                ]);
                $this->user->assignRole(EnumRole::CUSTOMER);
            });
            return $this->user;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * A customer the till records without making them a site account.
     *
     * Stored as a guest - the same kind of row guest checkout writes - so it
     * carries the Customer role and appears in the POS customer list and on the
     * admin Customers page, but LoginController refuses it and nobody knows its
     * password. If the person later signs up on the storefront with the same
     * phone, SignupController upgrades this row rather than creating a second
     * one, so their shop purchases stay with them.
     *
     * @throws Exception
     */
    public function storePosCustomer(PosCustomerRequest $request): User
    {
        try {
            $user = DB::transaction(function () use ($request) {
                $user = User::create([
                    'name'              => $request->name,
                    'email'             => $request->email ?: null,
                    'phone'             => $request->phone,
                    'username'          => AppLibrary::username($request->name),
                    // Never used: a guest cannot log in, and signing up sets a
                    // real password.
                    'password'          => Hash::make(Str::random(40)),
                    'email_verified_at' => now(),
                    'status'            => $request->status,
                    'country_code'      => $request->country_code,
                    'is_guest'          => Ask::YES,
                ]);
                $user->assignRole(EnumRole::CUSTOMER);

                return $user;
            });

            // Sent after the response, like the POS order SMS: the queue runs
            // sync, so a listener runs inside this request, and the gateway can
            // wait up to 30s on a bad connection - the cashier would be left
            // staring at the form for all of it.
            $userId = $user->id;
            app()->terminating(fn() => SendPosCustomerSms::dispatch(['user_id' => $userId]));

            return $user;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(CustomerRequest $request, User $customer)
    {
        $this->assertPlainCustomer($customer);

        try {
            DB::transaction(function () use ($customer, $request) {
                $this->user               = $customer;
                $this->user->name         = $request->name;
                $this->user->email        = $request->email ?: null;
                $this->user->phone        = $request->phone;
                $this->user->status       = $request->status;
                $this->user->country_code = $request->country_code;
                if ($request->password) {
                    $this->user->password = Hash::make($request->password);
                }
                $this->user->save();

                // The same two moments the administrator and employee pages
                // revoke at: a switched-off account and a new password have to
                // end the sessions that are already open, or the customer goes
                // on ordering from the tab that still holds the token (Sanctum
                // tokens here never expire - ninety idle days for a customer).
                // Scoped to those two: a name correction must not sign a
                // shopper out mid-checkout.
                if ((int) $this->user->status !== Status::ACTIVE || $request->password) {
                    $this->user->tokens()->delete();
                }
            });
            return $this->user;
        } catch (Exception $exception) {
            DB::rollBack();
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function show(User $customer): User
    {
        $this->assertPlainCustomer($customer);

        try {
            return $customer;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function destroy(User $customer)
    {
        $this->assertPlainCustomer($customer);

        try {
            // User 2 is the demo customer account.
            if ($customer->id != 2) {
                DB::transaction(function () use ($customer) {
                    $customer->addresses()->delete();
                    $customer->delete();
                });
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
     * Money into a customer's wallet by hand, with the record the wallet tab
     * shows: who moved it, why, and the balance before and after.
     *
     * @throws Exception 422 when the target is not a plain customer
     */
    public function creditWallet(User $customer, float $amount, string $note): Transaction
    {
        $this->assertPlainCustomer($customer);

        return $this->moveWallet($customer, abs($amount), $note, 'manual_credit', '+');
    }

    /**
     * Money out of a customer's wallet by hand. Never below zero.
     *
     * @throws Exception 422 when the target is not a plain customer, or the wallet holds less
     */
    public function debitWallet(User $customer, float $amount, string $note): Transaction
    {
        $this->assertPlainCustomer($customer);

        return $this->moveWallet($customer, -abs($amount), $note, 'manual_debit', '-');
    }

    /**
     * The one write behind both. The customer row is locked while its balance
     * changes: two staff crediting at the same moment used to read the same
     * old balance, and one credit was lost. The balance check runs under the
     * same lock for the same reason.
     *
     * @throws Exception
     */
    private function moveWallet(User $customer, float $amount, string $note, string $type, string $sign): Transaction
    {
        try {
            return DB::transaction(function () use ($customer, $amount, $note, $type, $sign) {
                $locked = User::whereKey($customer->id)->lockForUpdate()->firstOrFail();
                $before = round((float) $locked->balance, 6);
                $after  = round($before + $amount, 6);

                if ($after < 0) {
                    throw new Exception(trans('all.message.wallet_insufficient_balance'), 422);
                }

                $locked->balance = $after;
                $locked->save();
                $customer->balance = $after;

                return Transaction::create([
                    'user_id'        => $customer->id,
                    'admin_id'       => Auth::id(),
                    // Two movements in the same second used to get the same number.
                    'transaction_no' => ($sign === '+' ? 'WC-' : 'WD-') . now()->format('ymdHis') . '-' . $customer->id . '-' . strtoupper(Str::random(4)),
                    'amount'         => abs($amount),
                    'payment_method' => $type,
                    'type'           => $type,
                    'sign'           => $sign,
                    'note'           => $note,
                    'balance_before' => $before,
                    'balance_after'  => $after,
                ]);
            });
        } catch (Exception $exception) {
            if ($exception->getCode() === 422) {
                throw $exception;
            }
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function changePassword(UserChangePasswordRequest $request, User $customer): User
    {
        $this->assertPlainCustomer($customer);

        try {
            $customer->password = Hash::make($request->password);
            $customer->save();
            // Staff set a new password here to evict whoever took the account
            // over; the thief's existing token has to go with it.
            $customer->tokens()->delete();
            return $customer;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function changeImage(ChangeImageRequest $request, User $customer): User
    {
        $this->assertPlainCustomer($customer);

        try {
            // A photo of a person, kept like the ones customers upload
            // themselves: no EXIF/GPS, a random name (CustomerPhoto).
            if ($request->image) {
                CustomerPhoto::replace($customer, $request->file('image'), 'profile');
            }
            return $customer;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
