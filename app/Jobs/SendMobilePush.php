<?php

namespace App\Jobs;

use App\Exceptions\FirebaseMessagingException;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Services\FirebaseMessaging;
use App\Services\MobileNotifications;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class SendMobilePush implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 22;

    public function __construct(private readonly string $notificationId, private readonly int $deviceId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 180];
    }

    public function handle(FirebaseMessaging $firebase, MobileNotifications $notifications): void
    {
        $settings = IntegrationSetting::query()->where('provider', 'firebase')->where('push_enabled', true)->whereNotNull('api_key')->first();
        if ($settings === null) {
            return;
        }

        $error = DB::transaction(function () use ($firebase, $notifications, $settings): ?FirebaseMessagingException {
            $device = DB::table('mobile_devices')->where('id', $this->deviceId)->lockForUpdate()->first();
            if ($device === null || ! DB::table('mobile_sessions')->where('id', $device->mobile_session_id)->where('refresh_expires_at', '>', now())->exists()) {
                return null;
            }

            $user = User::query()->find($device->user_id);
            $notification = $user === null || $user->isBlocked() ? null : $notifications->inbox($user)->whereKey($this->notificationId)->first();
            if ($notification === null || ! $notifications->allowed($user, $notification->data['category'])) {
                return null;
            }

            $diagnostics = IntegrationSetting::query()->whereKey($settings->id)->where('api_key', $settings->getRawOriginal('api_key'))->toBase();
            try {
                $firebase->send($settings, Crypt::decryptString($device->token), $notifications->content($notification->data, $device->language), $notification->id);
                $diagnostics->update(['push_accepted_at' => now(), 'push_error' => null]);
            } catch (DecryptException) {
                DB::table('mobile_devices')->where('id', $device->id)->delete();
            } catch (FirebaseMessagingException $error) {
                if (in_array($error->reason, ['unregistered', 'wrong_project'], true)) {
                    DB::table('mobile_devices')->where('id', $device->id)->delete();

                    return null;
                }
                $diagnostics->update(['push_error' => $error->reason]);

                return $error;
            }

            return null;
        });

        if ($error?->retryable) {
            if ($error->retryAfter > 0 && $this->attempts() < $this->tries) {
                $this->release(min(3600, max($error->retryAfter, $this->backoff()[$this->attempts() - 1])));

                return;
            }

            throw $error;
        }

        if ($error !== null) {
            $this->fail($error);
        }
    }
}
