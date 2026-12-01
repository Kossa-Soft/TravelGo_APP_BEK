<?php

use App\Models\MobileSession;
use App\Models\PhoneVerification;
use App\Services\NotificationCampaigns;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune', ['--model' => [PhoneVerification::class, MobileSession::class]])->daily();

Schedule::command('travelgo:publish-due')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => app(NotificationCampaigns::class)->dispatchDue())->name('notification-campaigns')->everyMinute()->withoutOverlapping(5);

Schedule::call(function (): void {
    DB::table('notifications')->where('created_at', '<=', now()->subDays(90))->delete();
    DB::table('mobile_known_devices')->where('seen_at', '<=', now()->subDays(90))->delete();
})->name('prune-mobile-notifications')->daily()->withoutOverlapping();
