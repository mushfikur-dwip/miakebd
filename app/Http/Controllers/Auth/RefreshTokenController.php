<?php

namespace App\Http\Controllers\Auth;


use Exception;
use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Http\Requests\TokenStoreRequest;
use App\Support\TokenIdle;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;


class RefreshTokenController extends Controller
{
    /**
     * Swaps a token for a fresh one.
     *
     * It used to mint a new token and leave the old one alive, and it never
     * looked at the token's age. So one leaked token could be turned into any
     * number of spares - each surviving the original being revoked - and once
     * SANCTUM_TOKEN_EXPIRATION is set, an expired token would still have
     * bought a brand-new one. Now it is a rotation: the presented token must be
     * live, belong to an active account, and is deleted as the new one is
     * issued.
     */
    public function refreshToken(TokenStoreRequest $request)
    {
        try {
            // Idle expiry first (App\Support\TokenIdle), and OUTSIDE the
            // rotation transaction: the check deletes an idle token, as every
            // authenticated route does, and that deletion has to survive the
            // refusal below. This route never asked, so a token copied off a
            // lost phone months ago could be swapped for a brand-new live one.
            $presented = PersonalAccessToken::findToken((string) $request->token);
            if ($presented && TokenIdle::expired($presented)) {
                throw new Exception('invalid token');
            }

            return DB::transaction(function () use ($request) {
                $token = PersonalAccessToken::findToken((string) $request->token);

                // Serialise rotations: two simultaneous requests must not both
                // turn the same bearer token into independent live sessions.
                $token = $token?->newQuery()->whereKey($token->getKey())->lockForUpdate()->first();
                $user = $token?->tokenable;

                if (!$token || !$user || $this->expired($token) || (int) $user->status === Status::INACTIVE) {
                    throw new Exception('invalid token');
                }

                // Rotation cannot grant extra abilities or remove a token's
                // explicit lifetime. createToken() otherwise defaults to ['*'].
                $newToken = $user->createToken(
                    $token->name ?: 'auth_token',
                    $token->abilities,
                    $token->expires_at
                )->plainTextToken;
                $token->delete();

                return new JsonResponse([
                    'token' => $newToken,
                ], 201);
            });
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => trans('all.message.token_is_invalid')], 422);
        }
    }

    private function expired(PersonalAccessToken $token): bool
    {
        if ($token->expires_at && $token->expires_at->isPast()) {
            return true;
        }

        $minutes = config('sanctum.expiration');

        return $minutes && $token->created_at && $token->created_at->lte(now()->subMinutes((int) $minutes));
    }
}
