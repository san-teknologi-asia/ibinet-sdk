<?php

namespace Ibinet\Helpers;

use Ibinet\Models\UserDevice;
use Illuminate\Support\Facades\DB;

/**
 * An IBOS mobile account works on one phone only. The first login binds the
 * phone (users.device_unique_id, the app's Android ID); another phone is
 * refused until IDC > Users > Reset Device frees the account.
 */
class MobileDeviceHelper
{
    /** Name of the Sanctum token IBOS issues at mobile login. */
    public const TOKEN_NAME = 'ibos-mobile';

    /**
     * Token names IBOS has issued. Other apps share personal_access_tokens, so
     * revoking is limited to these names.
     */
    public const TOKEN_NAMES = [self::TOKEN_NAME, 'authToken'];

    /**
     * Sign the user out of IBOS mobile everywhere: revoke its API tokens and
     * drop its push registrations, so a phone it left gets neither.
     */
    public static function signOut(string $userId): void
    {
        DB::table('personal_access_tokens')
            ->where('tokenable_id', $userId)
            ->whereIn('name', self::TOKEN_NAMES)
            ->delete();

        UserDevice::where('user_id', $userId)->delete();
    }

    /** Free the account for a new phone: unbind the old one and sign it out. */
    public static function reset(string $userId): void
    {
        DB::transaction(function () use ($userId) {
            DB::table('users')->where('id', $userId)->update([
                'device_unique_id' => null,
                'device_id' => null,
            ]);

            self::signOut($userId);
        });
    }
}
