<?php

namespace App\Services;

use Exception;
use App\Enums\Ask;
use App\Models\User;
use App\Enums\Role as EnumRole;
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
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            return User::with('media', 'addresses')->role(EnumRole::CUSTOMER)->where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->userFilter)) {
                        if ($key == 'phone') {
                            $query->whereRaw("CONCAT(country_code, phone) LIKE ?", ["%{$request}%"]);
                        } else {
                            $query->where($key, 'like', '%' . $request . '%');
                        }
                    }
                }
            })->orderBy($orderColumn, $orderType)->$method(
                $methodValue
            );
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
                $this->user = User::create([
                    'name'              => $request->name,
                    'email'             => $request->email,
                    'phone'             => $request->phone,
                    'username'          => $this->username($request->email),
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
                $this->user->email        = $request->email;
                $this->user->phone        = $request->phone;
                $this->user->status       = $request->status;
                $this->user->country_code = $request->country_code;
                if ($request->password) {
                    $this->user->password = Hash::make($request->password);
                }
                $this->user->save();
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
     * @throws Exception
     */
    public function changePassword(UserChangePasswordRequest $request, User $customer): User
    {
        $this->assertPlainCustomer($customer);

        try {
            $customer->password = Hash::make($request->password);
            $customer->save();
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
            if ($request->image) {
                $customer->clearMediaCollection('profile');
                $customer->addMediaFromRequest('image')->toMediaCollection('profile');
            }
            return $customer;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
