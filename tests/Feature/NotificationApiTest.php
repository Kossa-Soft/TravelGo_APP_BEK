<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\AccountSecurityNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_are_localized_paginated_and_private(): void
    {
        $this->freezeTime();
        [$first, $tokens] = $this->signIn('+12025550151', 'uk');
        [$other, $otherTokens] = $this->signIn('+12025550152', 'en');
        $first->notify(new AccountSecurityNotification('password_changed'));
        $first->notify(new AccountSecurityNotification('phone_changed'));
        $other->notify(new AccountSecurityNotification('phone_changed'));

        $this->getJson('/v1/me/notifications')->assertUnauthorized();
        $this->withToken($tokens['accessToken']);
        $page = $this->getJson('/v1/me/notifications?limit=1', ['Accept-Language' => 'fr'])
            ->assertOk()->assertJsonCount(1, 'items')->json();
        $id = $page['items'][0]['id'];
        $this->assertContains($page['items'][0]['title'], ['Mot de passe modifié', 'Numéro de téléphone modifié']);
        $this->getJson('/v1/me/notifications?limit=1&cursor='.urlencode($page['nextCursor']))
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('nextCursor', null)->assertJsonMissing(['id' => $id]);

        $this->withToken($otherTokens['accessToken'])->getJson('/v1/me/notifications?cursor='.urlencode($page['nextCursor']))
            ->assertBadRequest()->assertJsonPath('error.code', 'INVALID_CURSOR');
        $this->postJson('/v1/me/notifications/'.$id.'/read')->assertNotFound();

        $this->withToken($tokens['accessToken'])->getJson('/v1/me/notifications/unread-count')->assertJsonPath('count', 2);
        $this->postJson('/v1/me/notifications/'.$id.'/read')->assertNoContent();
        $this->postJson('/v1/me/notifications/'.$id.'/read')->assertNoContent();
        $this->getJson('/v1/me/notifications/unread-count')->assertJsonPath('count', 1);
        $this->postJson('/v1/me/notifications/read-all')->assertNoContent();
        $this->getJson('/v1/me/notifications/unread-count')->assertJsonPath('count', 0);
        $this->withToken($otherTokens['accessToken'])->getJson('/v1/me/notifications/unread-count')->assertJsonPath('count', 1);
    }

    public function test_settings_can_be_updated_without_suppressing_legacy_system_notifications(): void
    {
        [$user, $tokens] = $this->signIn('+12025550151', 'en');
        $this->withToken($tokens['accessToken'])->getJson('/v1/me/notification-settings')->assertExactJson([
            'enabled' => true, 'cities' => true, 'routes' => true, 'appUpdates' => true, 'recommendations' => false,
        ]);
        $this->patchJson('/v1/me/notification-settings', ['system' => false])->assertBadRequest();
        $this->patchJson('/v1/me/notification-settings', ['enabled' => false, 'recommendations' => true])
            ->assertOk()->assertJsonPath('routes', true)->assertJsonPath('enabled', false)->assertJsonPath('recommendations', true);

        $this->patchJson('/v1/me', ['notificationCountry' => 'UA'])->assertOk()->assertJsonPath('notificationCountry', 'UA');
        $user->notify(new AccountSecurityNotification('password_changed'));
        $user->notify(new AccountSecurityNotification('phone_changed'));
        DB::table('notifications')->where('type', 'phone_changed')->update(['created_at' => now()->subDays(91)]);

        $this->getJson('/v1/me/notifications')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.title', 'Password changed');
    }

    public function test_device_registration_is_idempotent_and_is_revoked_on_logout(): void
    {
        [$user, $tokens] = $this->signIn('+12025550151');
        [$other, $otherTokens] = $this->signIn('+12025550152');
        $device = ['token' => 'test-firebase-device-token', 'platform' => 'ios', 'language' => 'de', 'installationId' => (string) Str::uuid()];

        $this->withToken($tokens['accessToken'])->postJson('/v1/me/devices', $device)->assertNoContent();
        $this->postJson('/v1/me/devices', $device)->assertNoContent();
        $this->assertDatabaseCount('mobile_devices', 1);
        $this->assertDatabaseMissing('mobile_devices', ['token' => $device['token']]);

        $replacement = array_replace($device, ['token' => 'replacement-firebase-device-token']);
        $this->postJson('/v1/me/devices', $replacement)->assertNoContent();
        $this->assertDatabaseCount('mobile_devices', 1);
        $this->assertDatabaseEmpty('notifications');

        $this->withToken($otherTokens['accessToken'])->deleteJson('/v1/me/devices', ['token' => $replacement['token']])->assertNoContent();
        $this->assertDatabaseHas('mobile_devices', ['user_id' => $user->id]);
        $new = array_replace($device, ['installationId' => (string) Str::uuid()]);
        $this->withToken($tokens['accessToken'])->postJson('/v1/me/devices', $new)->assertNoContent();
        $this->assertDatabaseHas('notifications', ['type' => 'new_device', 'notifiable_id' => $user->id]);

        $this->withToken($otherTokens['accessToken'])->postJson('/v1/me/devices', $new)->assertNoContent();
        $this->assertDatabaseHas('mobile_devices', ['user_id' => $other->id, 'token_hash' => hash('sha256', $new['token'])]);
        $this->postJson('/v1/auth/logout', ['refreshToken' => $otherTokens['refreshToken']])->assertNoContent();
        $this->assertDatabaseMissing('mobile_devices', ['user_id' => $other->id]);
        $this->assertDatabaseHas('mobile_devices', ['user_id' => $user->id]);
    }

    private function signIn(string $phone, string $language = 'en'): array
    {
        $user = User::factory()->create(['phone' => $phone, 'language' => $language, 'password' => 'test-mobile-password']);
        $response = $this->postJson('/v1/auth/login', ['phone' => $phone, 'password' => 'test-mobile-password'])->assertOk();

        return [$user, $response->json()];
    }
}
