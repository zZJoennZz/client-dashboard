<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\RegistrationController;
use App\Http\Middleware\EnsureDashboardModuleAccess;
use App\Http\Middleware\EnsureSystemAdminModuleAccess;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\RegisterResponse;
use App\Models\User;
use App\Models\AddonProduct;
use App\Models\MemberAddon;
use App\Policies\AddonProductPolicy;
use App\Policies\MemberAddonPolicy;
use App\Services\MemberActivityRecorder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Fortify;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(RegisterResponseContract::class, RegisterResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(AddonProduct::class, AddonProductPolicy::class);
        Gate::policy(MemberAddon::class, MemberAddonPolicy::class);

        Fortify::loginView('auth.login');
        Fortify::registerView(function () {
            $plans = \App\Models\MembershipPlan::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (\App\Models\MembershipPlan $plan): array => $plan->toTierArray())
                ->values()
                ->all();

            return view('auth.register', [
                'plans' => $plans,
                'selectedPlanSlug' => request()->query('plan'),
                'selectedInterval' => \App\Models\MembershipPlan::normalizeInterval((string) request()->query('interval', 'month')),
                'stripeConfigured' => app(\App\Services\StripePaymentService::class)->isConfigured(),
            ]);
        });
        Fortify::requestPasswordResetLinkView('auth.forgot-password');
        Fortify::resetPasswordView('auth.reset-password');
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(RegistrationController::class);
        $this->app['router']->aliasMiddleware('dashboard.module', EnsureDashboardModuleAccess::class);
        $this->app['router']->aliasMiddleware('system.module', EnsureSystemAdminModuleAccess::class);
        Gate::define('super-admin', fn (User $user): bool => $user->isSuperAdmin());
        Gate::define('system-admin', fn (User $user): bool => $user->isSystemAdministrator());
        Event::listen(Login::class, function (Login $login): void {
            if (! ($login->user instanceof User)) {
                return;
            }

            $login->user->forceFill(['last_login_at' => now()])->saveQuietly();
            if ($login->user->isSystemAdministrator() || ! request()->hasSession()) {
                return;
            }

            $session = request()->session();
            $recordedKey = 'member_login_activity_recorded_'.$login->user->id;
            if ($session->get($recordedKey, false)) {
                return;
            }

            $businesses = $login->user->businesses()
                ->wherePivot('status', 'active')
                ->orderByPivot('is_primary', 'desc')
                ->get(['clients.id']);
            $recorder = app(MemberActivityRecorder::class);
            if ($businesses->isEmpty()) {
                $recorder->record($login->user, 'login');
            } else {
                foreach ($businesses as $business) {
                    $recorder->record($login->user, 'login', $business->id);
                }
            }
            $session->put($recordedKey, true);
        });

        config([
            'fortify.home' => '/dashboard',
            'fortify.redirects.register' => '/dashboard',
        ]);
    }
}
