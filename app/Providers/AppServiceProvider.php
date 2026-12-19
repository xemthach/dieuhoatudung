<?php

namespace App\Providers;

use App\Models\User;
use App\Services\AI\AIQueueMonitor;
use App\Services\Media\R2ConnectionService;
use App\Services\Product\PromotionPriceResolver;
use App\Services\Settings\SettingService;
use App\Services\Settings\UploadSettingService;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Bind SettingService as singleton so the same instance is reused
        $this->app->singleton(SettingService::class, function () {
            return new SettingService;
        });

        $this->app->scoped(\App\Services\Faq\FaqSchema::class);
        $this->app->bind(\App\Services\Faq\FaqSearchService::class, \App\Services\Faq\DatabaseFaqSearch::class);

        // One active Promotion snapshot per request/job prevents Product-card N+1 queries.
        $this->app->scoped(PromotionPriceResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        mb_internal_encoding('UTF-8');
        mb_regex_encoding('UTF-8');
        ini_set('default_charset', 'UTF-8');
        // ── RBAC: super_admin bypasses ALL permission checks ─────────────
        Gate::before(function (User $user, string $ability) {
            if ($user->hasRole('super_admin')) {
                return true;
            }
        });

        Gate::after(function (User $user, string $ability, ?bool $result) {
            if ($result === false && request()?->is('admin*')) {
                Log::warning('permission_denied', [
                    'user_id' => $user->id,
                    'route' => request()->route()?->getName(),
                    'path' => request()->path(),
                    'permission_required' => $ability,
                    'method' => request()->method(),
                    'ip' => request()->ip(),
                    'timestamp' => now()->toIso8601String(),
                ]);
            }
        });

        // ── Track last login timestamp ───────────────────────────────────
        Event::listen(Login::class, function (Login $event) {
            /** @var User $user */
            $user = $event->user;
            $user->timestamps = false;
            $user->update(['last_login_at' => now()]);
            $user->timestamps = true;
        });

        Queue::before(function ($event): void {
            try {
                app(AIQueueMonitor::class)->heartbeat(
                    workerName: 'queue-worker',
                    queue: $event->job?->getQueue() ?: 'default',
                );
            } catch (\Throwable) {
                //
            }
        });

        Queue::after(function ($event): void {
            try {
                app(AIQueueMonitor::class)->heartbeat(
                    workerName: 'queue-worker',
                    queue: $event->job?->getQueue() ?: 'default',
                );
            } catch (\Throwable) {
                //
            }
        });

        // Apply the canonical database R2 settings to the Laravel disk.
        try {
            // Force Livewire to use local disk for temp uploads to prevent CORS/R2 issues
            Config::set('livewire.temporary_file_upload.disk', 'local');
            Config::set('livewire.temporary_file_upload.rules', [
                'required',
                'file',
                'max:'.app(UploadSettingService::class)->temporaryFileUploadMaxSizeKb(),
            ]);

            if (Schema::hasTable('site_settings')) {
                app(R2ConnectionService::class)->refreshFilesystemConfiguration();

                // Override mail config
                if ($mailer = setting('mail.mail_mailer')) {
                    Config::set('mail.default', $mailer);
                    Config::set("mail.mailers.{$mailer}.transport", $mailer == 'testmail' ? 'smtp' : $mailer);
                    Config::set("mail.mailers.{$mailer}.host", setting('mail.mail_host'));
                    Config::set("mail.mailers.{$mailer}.port", setting('mail.mail_port'));
                    Config::set("mail.mailers.{$mailer}.encryption", setting('mail.mail_encryption'));
                    Config::set("mail.mailers.{$mailer}.username", setting('mail.mail_username'));
                    Config::set("mail.mailers.{$mailer}.password", setting('mail.mail_password'));
                    Config::set('mail.from.address', setting('mail.mail_from_address', config('mail.from.address')));
                    Config::set('mail.from.name', setting('mail.mail_from_name', config('mail.from.name')));
                }
            }
        } catch (\Throwable $e) {
            // DB chưa sẵn sàng (fresh install) — bỏ qua
        }
    }
}
