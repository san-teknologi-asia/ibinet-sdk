<?php

use Ibinet\Helpers\ImpersonationHelper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

// Stop impersonating, from an app's banner. Registered by ImpersonationServiceProvider.
Route::middleware('web')->get('impersonation/leave', function (Request $request) {
    // Same fallback as SSOAuthenticate: IFAS and IBOS have no services.sso config.
    $sso = rtrim(config('services.sso.url') ?: env('SSO_URL', 'https://sso.ibinet.net'), '/');

    if (!ImpersonationHelper::active()) {
        return redirect()->away($sso);
    }

    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->away($sso . '/impersonate/leave');
})->name('ibinet.impersonation.leave');
