<?php

namespace App\Services;

use App\Jobs\SendMobilePush;
use App\Models\IntegrationSetting;
use App\Models\MobileSession;
use App\Models\User;
use App\Notifications\AccountSecurityNotification;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

class MobileNotifications
{
    public const array DEFAULTS = [
        'enabled' => true, 'cities' => true, 'routes' => true, 'appUpdates' => true, 'recommendations' => false,
    ];

    public const array CATEGORIES = ['cities', 'routes', 'appUpdates', 'recommendations', 'system'];

    public const array LANGUAGES = ['uk', 'en', 'de', 'es', 'fr'];

    private const array SECURITY = [
        'password_changed' => [
            'uk' => ['Пароль змінено', 'Пароль вашого облікового запису TravelGo змінено.'],
            'en' => ['Password changed', 'Your TravelGo account password was changed.'],
            'de' => ['Passwort geändert', 'Das Passwort deines TravelGo-Kontos wurde geändert.'],
            'es' => ['Contraseña cambiada', 'Se cambió la contraseña de tu cuenta TravelGo.'],
            'fr' => ['Mot de passe modifié', 'Le mot de passe de votre compte TravelGo a été modifié.'],
        ],
        'phone_changed' => [
            'uk' => ['Номер телефону змінено', 'Номер телефону вашого облікового запису TravelGo змінено.'],
            'en' => ['Phone number changed', 'Your TravelGo account phone number was changed.'],
            'de' => ['Telefonnummer geändert', 'Die Telefonnummer deines TravelGo-Kontos wurde geändert.'],
            'es' => ['Número de teléfono cambiado', 'Se cambió el número de teléfono de tu cuenta TravelGo.'],
            'fr' => ['Numéro de téléphone modifié', 'Le numéro de téléphone de votre compte TravelGo a été modifié.'],
        ],
        'new_device' => [
            'uk' => ['Вхід із нового пристрою', 'У ваш обліковий запис TravelGo увійшли з нового пристрою.'],
            'en' => ['New device sign-in', 'A new device signed in to your TravelGo account.'],
            'de' => ['Anmeldung auf einem neuen Gerät', 'Ein neues Gerät wurde bei deinem TravelGo-Konto angemeldet.'],
            'es' => ['Inicio de sesión en un dispositivo nuevo', 'Un dispositivo nuevo inició sesión en tu cuenta TravelGo.'],
            'fr' => ['Connexion sur un nouvel appareil', 'Un nouvel appareil s’est connecté à votre compte TravelGo.'],
        ],
    ];

    public function inbox(User $user): MorphMany
    {
        return $user->notifications()->where('created_at', '>', now()->subDays(90));
    }

    public function settings(User $user): array
    {
        return array_replace(self::DEFAULTS, array_intersect_key($user->notification_settings ?? [], self::DEFAULTS));
    }

    public function allowed(User $user, string $category): bool
    {
        $settings = $this->settings($user);

        return $category === 'system' || ($settings['enabled'] && ($settings[$category] ?? false));
    }

    public function content(array $data, string $language): array
    {
        if (isset(self::SECURITY[$data['event'] ?? ''])) {
            $translations = self::SECURITY[$data['event']];
            [$title, $body] = $translations[$language] ?? $translations['en'];
        } else {
            $title = $data['title'][$language] ?? $data['title']['en'] ?? '';
            $body = $data['body'][$language] ?? $data['body']['en'] ?? '';
        }

        return ['title' => $title, 'body' => $body];
    }

    public function security(User $user, string $event): void
    {
        $notification = new AccountSecurityNotification($event);
        $notification->id = (string) Str::uuid();
        $user->notify($notification);
        $this->queuePush($user, $notification->id);
    }

    public function queuePush(User $user, string $notificationId, ?bool $enabled = null, ?array $deviceIds = null): void
    {
        $enabled ??= IntegrationSetting::query()->where('provider', 'firebase')->where('push_enabled', true)->whereNotNull('api_key')->exists();
        if (! $enabled) {
            return;
        }

        $devices = $deviceIds ?? DB::table('mobile_devices')->where('user_id', $user->id)->pluck('id');
        foreach ($devices as $device) {
            // The database queue shares the transaction with notification creation.
            SendMobilePush::dispatch($notificationId, (int) $device)->onConnection('database')->onQueue('mobile-push')->beforeCommit();
        }
    }

    public function registerDevice(User $user, MobileSession $session, #[SensitiveParameter] string $token, string $platform, string $language, ?string $installation): void
    {
        $hash = hash('sha256', $token);
        $installationHash = $installation === null ? null : hash_hmac('sha256', strtolower($installation), (string) config('app.key'));
        if ($installationHash !== null) {
            DB::table('mobile_devices')->where('user_id', $user->id)->where('installation_hash', $installationHash)
                ->where('token_hash', '!=', $hash)->delete();
        }

        DB::table('mobile_devices')->upsert([[
            'user_id' => $user->id,
            'mobile_session_id' => $session->id,
            'token_hash' => $hash,
            'installation_hash' => $installationHash,
            'token' => Crypt::encryptString($token),
            'platform' => $platform,
            'language' => $language,
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['token_hash'], ['user_id', 'mobile_session_id', 'installation_hash', 'token', 'platform', 'language', 'updated_at']);

        if ($installationHash !== null) {
            $known = DB::table('mobile_known_devices')->where('user_id', $user->id);
            $hasHistory = (clone $known)->exists();
            $previouslySeen = (clone $known)->where('installation_hash', $installationHash)->exists();
            DB::table('mobile_known_devices')->upsert([[
                'user_id' => $user->id, 'installation_hash' => $installationHash, 'seen_at' => now(),
            ]], ['user_id', 'installation_hash'], ['seen_at']);
            if ($hasHistory && ! $previouslySeen) {
                $this->security($user, 'new_device');
            }
        }
    }

    public function removeDevice(MobileSession $session, #[SensitiveParameter] string $token): void
    {
        DB::table('mobile_devices')->where('mobile_session_id', $session->id)
            ->where('token_hash', hash('sha256', $token))->delete();
    }
}
