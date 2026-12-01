<?php

namespace App\Providers;

use App\Http\Controllers\Admin\MobileUserController;
use App\Http\Controllers\Admin\NotificationCampaignController;
use App\Models\AdminUser;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::define('integrations.alphasms.view', fn (AdminUser $admin): bool => $admin->hasPermission('integrations.alphasms.view'));
        Gate::define('integrations.alphasms.update', fn (AdminUser $admin): bool => $admin->hasPermission('integrations.alphasms.update'));

        Gate::define('integrations.firebase.view', fn (AdminUser $admin): bool => $admin->hasPermission('integrations.firebase.view'));
        Gate::define('integrations.firebase.update', fn (AdminUser $admin): bool => $admin->hasPermission('integrations.firebase.update'));
        Gate::define('integrations.view', fn (AdminUser $admin): bool => $admin->hasPermission('integrations.alphasms.view') || $admin->hasPermission('integrations.firebase.view'));

        Gate::define('staff.manage', fn (AdminUser $admin): bool => $admin->is_superadmin);

        foreach (array_keys(MobileUserController::PERMISSIONS + NotificationCampaignController::PERMISSIONS) as $permission) {
            Gate::define($permission, fn (AdminUser $admin): bool => $admin->hasPermission($permission));
        }

        RateLimiter::for('catalog', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('admin-login', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower(Str::limit($email, 255, '')) : '';

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('email:'.hash('sha256', $email)),
            ];
        });
    }
}
