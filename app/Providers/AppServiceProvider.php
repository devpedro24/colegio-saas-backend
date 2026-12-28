<?php

namespace App\Providers;

use App\Models\User;
use App\Notifications\SchoolMailChannel;
use App\Services\Ingreso\EnrollmentIntake;
use App\Services\SchoolMailFactory;
use App\Services\TenantPlanAccess;
use App\Support\AcademicTokenIndex;
use App\Support\NeonPostgresConnector;
use App\Support\RequestPerformance;
use App\Support\Storage\ClamAvScanner;
use App\Support\Storage\FileScanner;
use App\Support\Storage\NullScanner;
use App\Support\Storage\RejectingScanner;
use App\Tenancy\TenantDatabaseName;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Stancl\Tenancy\DatabaseConfig;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if ($this->app->environment('compartido')) {
            $this->app->bind('db.connector.pgsql', NeonPostgresConnector::class);
        }
        $this->app->scoped(AcademicTokenIndex::class);
        $this->app->scoped(RequestPerformance::class);
        $this->app->scoped(TenantPlanAccess::class);
        // Laravel interpreta STORAGE_SCANNER=null como null de PHP. El
        // aprobador sin antivirus solo se permite en desarrollo y pruebas.
        $this->app->bind(FileScanner::class, function () {
            return match (config('storage.scanner')) {
                'clamav' => app(ClamAvScanner::class),
                null, 'null' => $this->app->environment('local', 'testing') ? new NullScanner : new RejectingScanner,
                default => new RejectingScanner,
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (['support-create' => 5, 'support-reply' => 30, 'support-state' => 20] as $name => $attempts) {
            RateLimiter::for($name, function (Request $request) use ($name, $attempts) {
                $key = $name.'|'.(tenant()?->getKey() ?? 'platform').'|'.$request->user()?->getAuthIdentifier();
                $minute = Limit::perMinute($attempts)->by($key.':minute');
                return $name === 'support-create' ? [$minute, Limit::perHour(20)->by($key.':hour')] : $minute;
            });
        }
        app(ChannelManager::class)->extend('mail', fn ($app) => new SchoolMailChannel(
            new SchoolMailFactory, $app->make(Markdown::class)
        ));
        RateLimiter::for('school-mail-test', fn (Request $request) => Limit::perMinute(3)->by((string) tenant()?->getKey()));
        if (config('performance.enabled')) {
            DB::listen(function (QueryExecuted $query): void {
                app(RequestPerformance::class)->record($query->time);
            });
        }
        Event::listen('eloquent.created: *', function (string $event, array $payload): void {
            $model = $payload[0] ?? null;
            if ($model instanceof Model) {
                app(AcademicTokenIndex::class)->created($model);
            }
        });
        ResetPassword::createUrlUsing(function (User $user, string $token): string {
            $base = config('frontend.platform_url');
            if (tenancy()->initialized) {
                $base = app(EnrollmentIntake::class)->baseUrl();
            }

            return $base.'/auth/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]);
        });
        RateLimiter::for('campus-school', fn (Request $request) => Limit::perMinute(12)->by('school:'.$request->ip()));
        RateLimiter::for('campus-demo', fn (Request $request) => [
            Limit::perHour(5)->by('demo-ip:'.$request->ip()),
            Limit::perHour(100)->by('demo-platform'),
        ]);
        RateLimiter::for('account-security', function (Request $request) {
            return Limit::perMinute(5)->by($request->getHost().'|'.$request->ip());
        });
        RateLimiter::for('ingreso-access', function (Request $r) {
            $identifier = $r->input('email') ?: $r->input('numero_documento') ?: $r->input('access') ?: $r->cookie('ingreso_challenge') ?: $r->input('pin');
            $identifier = is_string($identifier) ? strtolower(substr($identifier, 0, 1024)) : 'invalid-input';

            return [
                Limit::perMinute(5)->by('ingreso-ip|'.$r->getHost().'|'.$r->ip()),
                Limit::perHour(5)->by('ingreso-secret|'.$r->getHost().'|'.hash('sha256', $identifier)),
            ];
        });
        RateLimiter::for('ingreso-upload', fn (Request $r) => [
            Limit::perMinute(5)->by($r->getHost().'|'.$r->ip()),
            Limit::perDay(100)->by($r->getHost().'|'.$r->ip()),
        ]);
        RateLimiter::for('mfa', fn (Request $request) => Limit::perMinute(5)
            ->by($request->getHost().'|'.$request->user()?->id.'|'.$request->path()));
        RateLimiter::for('school-uploads', function (Request $request): array {
            $principal = (string) (tenant()?->getTenantKey() ?? 'central').'|'.$request->user()?->id;

            return [
                Limit::perMinute(5)->by('upload-minute|'.$principal),
                Limit::perDay(100)->by('upload-day|'.$principal),
            ];
        });
        // Nombre de BD del colegio: tenant_<nombre>_<id corto> (RN-AI-001).
        DatabaseConfig::generateDatabaseNamesUsing(
            fn ($tenant) => TenantDatabaseName::for($tenant)
        );

        // El superadministrador suplantando un colegio PUEDE TODO (RN-RT-402):
        // el usuario sombra atraviesa cualquier gate de permiso de la ruta.
        Gate::before(fn (User $user) => $user->esSuperadminPlataforma() ? true : null);
    }
}
