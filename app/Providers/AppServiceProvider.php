<?php

namespace App\Providers;

use App\Models\Setting;
use App\Support\EmailLogger;
use App\Support\MailSettings;
use App\Support\PaystackSettings;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Livewire's default temporary-upload rule is 12 MB. Range clips are
        // larger than that, so the file never attached and the public play
        // button was left with an empty URL. 524288 KB = 512 MB, matching
        // nginx, PHP, and the video form. Media Library has its own 10 MB cap
        // that rejects the file on save, so it must match too (bytes).
        config([
            'livewire.temporary_file_upload.rules' => ['required', 'file', 'max:524288'],
            'livewire.temporary_file_upload.max_upload_time' => 15,
            'media-library.max_file_size' => 512 * 1024 * 1024,
        ]);

        // Let the admin-configured mail and Paystack settings (settings
        // table) override the .env defaults without a deploy. No-ops until
        // the settings table exists. The settings memo is static, so drop
        // any copy left by a previous app instance in the same process
        // (tests boot many).
        Setting::forgetLoaded();
        MailSettings::apply();
        PaystackSettings::apply();

        // Queue workers are long-lived and every site email is queued, so the
        // boot-time apply above would pin the worker to whatever mailer was
        // saved when it started. Re-read before each job and drop resolved
        // mailer instances so admin changes take effect immediately. The
        // Paystack settings are re-applied too so a queued refund job sees
        // any rotated secret without a worker restart.
        Queue::before(function (): void {
            Setting::forgetLoaded();
            MailSettings::apply();
            PaystackSettings::apply();
            Mail::forgetMailers();
        });

        Event::listen(fn (MessageSent $event) => EmailLogger::sent($event));
        Event::listen(fn (JobFailed $event) => EmailLogger::failed($event));
    }
}
