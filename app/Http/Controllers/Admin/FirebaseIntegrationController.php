<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\FirebaseMessagingException;
use App\Http\Controllers\Controller;
use App\Models\IntegrationSetting;
use App\Services\FirebaseMessaging;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FirebaseIntegrationController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'firebase_credentials' => ['nullable', 'string', 'max:16000'],
            'push_enabled' => ['required', 'boolean'],
            'admin_password' => ['bail', 'required', 'string', 'regex:/\A[^\x00]{1,72}\z/', 'current_password:admin'],
        ], ['admin_password.current_password' => 'Пароль администратора не совпадает.']);

        $key = $data['firebase_credentials'] ?? null;
        if ($key !== null) {
            try {
                FirebaseMessaging::credentials($key);
            } catch (FirebaseMessagingException) {
                throw ValidationException::withMessages(['firebase_credentials' => 'Вставьте JSON ключа сервисного аккаунта Firebase.']);
            }
        }

        DB::transaction(function () use ($request, $data, $key): void {
            $settings = IntegrationSetting::query()->where('provider', 'firebase')->lockForUpdate()->firstOrFail();
            if ($key === null && $settings->getRawOriginal('api_key') === null && $data['push_enabled']) {
                throw ValidationException::withMessages(['firebase_credentials' => 'Для включения push сначала сохраните ключ Firebase.']);
            }

            if ($key !== null) {
                $settings->api_key = $key;
                $settings->push_checked_at = null;
                $settings->push_accepted_at = null;
                $settings->push_error = null;
            }
            $settings->push_enabled = $data['push_enabled'];
            $changed = array_values(array_intersect(array_keys($settings->getDirty()), ['api_key', 'push_enabled']));
            if ($changed !== []) {
                $settings->save();
                DB::table('integration_audit_events')->insert([
                    'admin_user_id' => $request->user('admin')->getAuthIdentifier(),
                    'integration_setting_id' => $settings->id,
                    'changed_fields' => json_encode($changed, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
        });

        return to_route('admin.integrations.show')->with('status', 'Настройки Firebase сохранены.');
    }

    public function check(FirebaseMessaging $firebase): RedirectResponse
    {
        $settings = IntegrationSetting::query()->where('provider', 'firebase')->firstOrFail();
        $matching = IntegrationSetting::query()->whereKey($settings->id)->where('api_key', $settings->getRawOriginal('api_key'))->toBase();
        try {
            $firebase->check($settings);
        } catch (FirebaseMessagingException $error) {
            $matching->update(['push_error' => $error->reason]);

            return to_route('admin.integrations.show')->withErrors(['firebase' => $error->getMessage()]);
        }

        $matching->update(['push_checked_at' => now(), 'push_error' => null]);

        return to_route('admin.integrations.show')->with('status', 'Firebase принял проверочный запрос.');
    }
}
