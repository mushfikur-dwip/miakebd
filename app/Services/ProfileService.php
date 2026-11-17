<?php

namespace App\Services;

use Exception;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\ProfileRequest;
use App\Http\Requests\ChangeImageRequest;
use App\Http\Requests\ChangePasswordRequest;
use App\Libraries\QueryExceptionLibrary;
use App\Models\User;
use App\Support\CustomerPhoto;

class ProfileService
{

    /**
     * @param ProfileRequest $request
     * @return \Illuminate\Contracts\Auth\Authenticatable|null
     * @throws Exception
     */
    public function update(ProfileRequest $request): ?\Illuminate\Contracts\Auth\Authenticatable
    {
        try {
            $user               = User::find(auth()->user()->id);
            if (!blank($user)) {
                // An address nobody has proved is not a verified address. The
                // stamp used to survive the change, so a new email typed here
                // read as verified and a forgot-password by email went to it.
                if ($request->get('email') !== $user->email) {
                    $user->email_verified_at = null;
                }
                $user->name         = $request->name;
                $user->phone        = $request->get('phone');
                $user->email        = $request->get('email');
                $user->country_code = $request->get('country_code');
                $user->save();
            }

            // Rebuilt without EXIF/GPS, under a random name; the old photo
            // goes only once the new one is in (CustomerPhoto).
            if ($request->image) {
                CustomerPhoto::replace($user, $request->file('image'), 'profile');
            }

            return $user;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @param ChangePasswordRequest $request
     * @return \Illuminate\Contracts\Auth\Authenticatable|null
     * @throws Exception
     */
    public function changePassword(ChangePasswordRequest $request): ?\Illuminate\Contracts\Auth\Authenticatable
    {
        try {
            $user           = User::find(auth()->user()->id);
            $user->password = bcrypt($request->get('new_password'));
            $user->save();

            // Changing a password is how someone locks out whoever else has
            // the account - but every other token stayed valid. Only the
            // session making the change survives.
            $current        = auth()->user()->currentAccessToken();
            $currentTokenId = $current instanceof \Laravel\Sanctum\PersonalAccessToken ? $current->id : null;
            $user->tokens()->when($currentTokenId, fn($query) => $query->where('id', '!=', $currentTokenId))->delete();

            return $user;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function changeImage(ChangeImageRequest $request)
    {
        try {
            $user = User::find(auth()->user()->id);
            if ($request->image) {
                CustomerPhoto::replace($user, $request->file('image'), 'profile');
            }
            $user->save();
            return $user;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }
}
