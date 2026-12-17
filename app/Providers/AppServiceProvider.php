<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        RateLimiter::for('fund-public', fn (Request $r) => Limit::perMinute(90)->by('fund-public:'.$r->ip()));
        RateLimiter::for('fund-submission', fn (Request $r) => Limit::perMinutes(10, 5)->by('fund-submit:'.$r->ip()));
        RateLimiter::for('fund-receipt', fn (Request $r) => Limit::perMinute(12)->by('fund-receipt:'.$r->ip()));
        RateLimiter::for('fund-webhook', fn (Request $r) => Limit::perMinute(30)->by('fund-webhook:'.$r->ip()));
        RateLimiter::for('fund-private', fn (Request $r) => Limit::perMinute(180)->by('fund-private:'.$r->user()?->id));
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (config('shared.database') && ! app()->runningUnitTests() && (str_starts_with($event->command ?? '', 'migrate') || in_array($event->command, ['db:wipe', 'db:seed'], true))) {
                throw new \RuntimeException('قاعدة البيانات مشتركة: أوامر إعادة البناء والمهاجرات العامة معطلة لحماية بيانات الأسرة.');
            }
        });
    }
}
