<?php

namespace Ibinet\Helpers;

use Ibinet\Models\User;

/**
 * SSO impersonation, as an app sees it.
 *
 * A user holding sso.user.impersonate can sign in to SSO as someone else
 * (SSO > Users > a user > Impersonate). While they do, the token SSO sends to
 * an app's authentication/{token} carries `impersonator_id` next to `user_id`.
 * The app signs in `user_id` exactly as usual, then calls remember() so that
 * its pages can show who is really at the keyboard (`ibinet::impersonation.banner`)
 * and activity logged meanwhile names them (ImpersonationServiceProvider).
 */
class ImpersonationHelper
{
    public const SESSION_KEY = 'ibinet_impersonator';

    /**
     * Remember who is impersonating, from the decrypted SSO token, or forget
     * it when the token is an ordinary sign-in. Call it right after the app
     * signs the token's user in.
     *
     * @param array $token the decrypted token: user_id, application_id and, when impersonating, impersonator_id
     */
    public static function remember(array $token): void
    {
        $impersonator = !empty($token['impersonator_id'])
            ? User::find($token['impersonator_id'])
            : null;

        if ($impersonator) {
            session()->put(self::SESSION_KEY, [
                'id' => $impersonator->id,
                'name' => $impersonator->name,
                'nik' => $impersonator->nik,
            ]);
        } else {
            session()->forget(self::SESSION_KEY);
        }
    }

    /**
     * Who is impersonating the signed-in user, as ['id', 'name', 'nik'], or
     * null when nobody is. Always null outside a web request.
     */
    public static function impersonator(): ?array
    {
        $request = request();

        if (!$request->hasSession()) {
            return null;
        }

        return $request->session()->get(self::SESSION_KEY);
    }

    public static function active(): bool
    {
        return self::impersonator() !== null;
    }
}
