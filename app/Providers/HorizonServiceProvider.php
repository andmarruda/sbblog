<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

/**
 * The queue panel at /admin/horizon (ADR 0003). The queue is shared by every tenant, so only
 * instance administrators may open it, in every environment.
 */
class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        $alerts = (string) config('sbblog.admin_alert_email');

        if ($alerts !== '') {
            Horizon::routeMailNotificationsTo($alerts);
        }
    }

    /**
     * Unlike Horizon's default, no free pass in the local environment.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn ($request) => Gate::check('viewHorizon', [$request->user()]));
    }

    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (?User $user = null) => $user !== null && Gate::forUser($user)->allows('admin'));
    }
}
