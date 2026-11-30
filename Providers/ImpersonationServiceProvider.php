<?php

namespace Ibinet\Providers;

use Ibinet\Helpers\ImpersonationHelper;
use Illuminate\Support\ServiceProvider;

/**
 * The app side of SSO impersonation (see ImpersonationHelper):
 *
 * - `ibinet::impersonation.banner`, included by the app layout: who is being
 *   impersonated, by whom, and a Stop button.
 * - `impersonation/leave` (route `ibinet.impersonation.leave`), what Stop
 *   opens: signs out of this app, then sends the browser to SSO, which signs
 *   back in as the impersonator. Signing out here matters, because this app's
 *   session would otherwise stay signed in as the impersonated user.
 * - Activity logged while impersonating gets `impersonated_by` in its
 *   properties. Its causer is the impersonated user, who didn't do it.
 */
class ImpersonationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'ibinet');
        $this->loadRoutesFrom(__DIR__ . '/../routes/impersonation.php');

        $this->tagActivityWithImpersonator();
    }

    private function tagActivityWithImpersonator(): void
    {
        $activityModel = config('activitylog.activity_model');

        if (!$activityModel || !class_exists($activityModel)) {
            return;
        }

        $activityModel::creating(function ($activity) {
            $impersonator = ImpersonationHelper::impersonator();

            if ($impersonator) {
                $activity->properties = collect($activity->properties ?? [])
                    ->put('impersonated_by', $impersonator);
            }
        });
    }
}
