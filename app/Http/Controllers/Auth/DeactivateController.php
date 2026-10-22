<?php

namespace App\Http\Controllers\Auth;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Exception;
use App\Libraries\QueryExceptionLibrary;


class DeactivateController extends Controller
{

    function deleteAccount(Request $request)
    {
        try {
            DB::transaction(function () use ($request) {
                $userRole = $request->user()->getMyRoleAttribute();
                $checkOrder = Order::where('user_id', auth()->user()->id)->whereNotIn('status', [OrderStatus::DELIVERED, OrderStatus::CANCELED, OrderStatus::REJECTED])->first();

                if($userRole !== Role::CUSTOMER){
                    throw new Exception(trans('all.message.only_customer_delete'), 422);
                }
                else if ($checkOrder) {
                    throw new Exception(trans('all.message.account_not_delete'), 422);
                } else {
                    $request->user()->tokens()->delete();
                    $request->user()->delete();
                    session()->flush();
                }
            });

            // The browser's HttpOnly auth cookie points at a token that no
            // longer exists; tell it to drop it (see App\Support\AuthCookie).
            return \App\Support\AuthCookie::clear(
                response(['status' => true, 'message' => trans("all.message.account_delete_success")]),
                $request
            );

        } catch (Exception $exception) {
            return response(['status' => false, 'message' => QueryExceptionLibrary::message($exception)], 422);
        }
    }
}
