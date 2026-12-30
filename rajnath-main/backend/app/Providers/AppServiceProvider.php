<?php

namespace App\Providers;

use App\Domain\Messaging\MailConfigurator;
use App\Http\Middleware\ApiResponseEnvelope;
use App\Http\Middleware\TrackAppRequest;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuditLogger::class);
        $this->app->singleton(SettingsRepository::class);
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());
        // /api/v1 envelope and no-store run outside auth and throttling, so their 401 and 429 answers get them too.
        $this->app->make(Kernel::class)->prependToMiddlewarePriority(ApiResponseEnvelope::class);
        if ($this->app->runningInConsole() && (string) config('app.url') !== '') {
            // Queue workers and the scheduler always build links from APP_URL, whatever request a job created
            // internally (ScanSitePages opens pages through the HTTP kernel).
            URL::forceRootUrl(rtrim((string) config('app.url'), '/'));
            if (str_starts_with((string) config('app.url'), 'https://')) {
                URL::forceScheme('https');
            }
        }
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Default-deny: only explicit permissions pass. Owners pass everything, and only while
        // their account is active. Non-staff users never pass staff abilities.
        Gate::before(function (User $user, string $ability) {
            if (! $user->isActive()) {
                return false;
            }
            if ($user->hasRole('owner')) {
                return true;
            }

            return null;
        });

        RateLimiter::for('staff-login', fn (Request $r) => [
            Limit::perMinute(5)->by('ip:'.$r->ip()),
            Limit::perMinute(5)->by('email:'.strtolower((string) $r->input('email'))),
        ]);
        // Code checks are counted per person (pending sign-in, signed-in user, or invitation), so a new
        // password sign-in does not start a fresh bucket; the daily cap stops slow guessing.
        RateLimiter::for('staff-mfa', function (Request $r) {
            $who = $r->session()->get('staff_pending')['id'] ?? $r->user()?->id;
            $key = $who ? 'mfa-user:'.$who : ($r->route('token') ? 'mfa-invite:'.hash('sha256', (string) $r->route('token')) : 'mfa-ip:'.$r->ip());

            return [Limit::perMinute(6)->by($key), Limit::perDay(50)->by('day:'.$key)];
        });
        RateLimiter::for('staff-account', fn (Request $r) => Limit::perMinute(5)->by('acct:'.($r->user()?->id ?: $r->ip())));
        // OTP endpoints: per IP and per identifier; the OTP service adds per-destination hourly caps.
        RateLimiter::for('otp', fn (Request $r) => [
            Limit::perMinute(10)->by('otp-ip:'.$r->ip()),
            Limit::perMinute(5)->by('otp-id:'.strtolower((string) ($r->input('identifier') ?? $r->input('phone') ?? $r->input('email') ?? $r->input('contact') ?? $r->input('challenge') ?? ($r->hasSession() ? $r->session()->getId() : $r->ip())))),
        ]);
        RateLimiter::for('tools', fn (Request $r) => Limit::perMinute(30)->by('tl:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('checkout', fn (Request $r) => Limit::perMinute(10)->by('co:'.($r->user()?->id ?: $r->ip())));
        // Calls rejoin by themselves after a drop: a fresh token each time, plus the call log.
        RateLimiter::for('call', fn (Request $r) => Limit::perMinute(40)->by('call:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('assistant', fn (Request $r) => [Limit::perMinute(6)->by('ai:'.($r->user()?->id ?: $r->ip())), Limit::perHour(60)->by('aih:'.$r->ip())]);
        RateLimiter::for('places', fn (Request $r) => Limit::perMinute(60)->by('pl:'.$r->ip()));
        // reviews: 10 sends or edits an hour per account
        RateLimiter::for('reviews', fn (Request $r) => Limit::perHour(10)->by('reviews:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('enquiry', fn (Request $r) => [Limit::perMinute(3)->by('enq:'.$r->ip()), Limit::perDay(30)->by('enqd:'.$r->ip())]);
        RateLimiter::for('analytics', fn (Request $r) => Limit::perMinute(120)->by('an:'.$r->ip()));
        // App screen views: the app sends a batch at most every 30 s (or at 20 views), so these caps leave room.
        RateLimiter::for('app-analytics', fn (Request $r) => [Limit::perMinute(20)->by('ana:'.$r->ip()), Limit::perMinute(10)->by('ani:'.TrackAppRequest::installId($r))]);
        RateLimiter::for('admin-ai', fn (Request $r) => Limit::perMinute(12)->by('u:'.$r->user()?->id));
        RateLimiter::for('provider-test', fn (Request $r) => Limit::perMinute(5)->by('u:'.$r->user()?->id));

        // Brand and contact details saved in Admin › Business settings replace the config defaults everywhere
        // (emails, SMS, WhatsApp, meeting titles, PDFs, payments). Queue workers pick up changes when they restart (hourly).
        $this->app->booted(fn () => rescue(function () {
            $saved = array_intersect_key(app(SettingsRepository::class)->all(), (array) config('brand'));
            config(['brand' => array_merge((array) config('brand'), array_filter($saved, fn ($v) => is_string($v) && trim($v) !== ''))]);
        }, null, false));

        // Apply SMTP settings saved in admin (falls back to .env MAIL_* when none are saved).
        $this->app->booted(fn () => rescue(fn () => app(MailConfigurator::class)->apply(), null, false));

        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip()));

        View::composer('*', function ($view) {
            static $brand;
            // Public, non-secret settings only (brand, contact, social, site…): views never get decrypted keys.
            $brand ??= rescue(fn () => array_intersect_key(app(SettingsRepository::class)->all(), array_flip(app(SettingsRepository::class)->publicKeys())), [], false);
            $view->with('site', fn (string $k, $d = null) => $brand[$k] ?? (config('brand')[$k] ?? $d));
        });
    }
}
