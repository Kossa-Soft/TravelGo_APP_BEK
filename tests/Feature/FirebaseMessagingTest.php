<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Services\MobileNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FirebaseMessagingTest extends TestCase
{
    use RefreshDatabase;

    private const string OAUTH = 'https://oauth2.googleapis.com/token';

    private const string SEND = 'https://fcm.googleapis.com/v1/projects/travelgo-test/messages:send';

    private const string DEVICE = 'test-firebase-device-token';

    public function test_firebase_settings_require_separate_permissions_and_check_without_sending(): void
    {
        $staff = AdminUser::factory()->create(['permissions' => ['integrations.alphasms.view', 'integrations.alphasms.update']]);
        $this->actingAs($staff, 'admin')->patch(route('admin.integrations.firebase.update'))->assertForbidden();

        $key = $this->credentials();
        $admin = AdminUser::factory()->create(['permissions' => ['integrations.firebase.view', 'integrations.firebase.update']]);
        $this->actingAs($admin, 'admin')->get(route('admin.integrations.show'))->assertOk()
            ->assertSee('Firebase Cloud Messaging')->assertDontSee('AlphaSMS');
        $this->from(route('admin.integrations.show'))->patch(route('admin.integrations.firebase.update'), [
            'firebase_credentials' => $key, 'push_enabled' => true, 'admin_password' => 'incorrect',
        ])->assertSessionHasErrors('admin_password')->assertSessionMissing('_old_input.firebase_credentials');
        $this->patch(route('admin.integrations.firebase.update'), [
            'firebase_credentials' => $key, 'push_enabled' => true, 'admin_password' => 'factory-password',
        ])->assertRedirect(route('admin.integrations.show'));
        $this->assertDatabaseMissing('integration_settings', ['provider' => 'firebase', 'api_key' => $key]);
        $this->assertDatabaseHas('integration_settings', ['provider' => 'firebase', 'push_enabled' => true]);
        $this->get(route('admin.integrations.show'))->assertOk()->assertSee('travelgo-test')->assertDontSee('BEGIN PRIVATE KEY');

        Http::preventStrayRequests();
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'fake-oauth-token', 'expires_in' => 3600]),
            self::SEND => Http::response([]),
        ]);
        $this->post(route('admin.integrations.firebase.check'))->assertSessionHas('status');
        Http::assertSent(fn (Request $request): bool => $request->url() === self::OAUTH
            && $request['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && count(explode('.', $request['assertion'])) === 3);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::SEND
            && $request['validate_only'] === true && ! isset($request['message']['token']));
        $this->assertNotNull(IntegrationSetting::query()->where('provider', 'firebase')->value('push_checked_at'));
    }

    public function test_firebase_push_retries_with_retry_after_and_removes_expired_tokens(): void
    {
        $settings = IntegrationSetting::query()->where('provider', 'firebase')->firstOrFail();
        $settings->api_key = $this->credentials();
        $settings->push_enabled = true;
        $settings->save();
        $user = User::factory()->create(['phone' => '+12025550153', 'password' => 'test-mobile-password',
            'notification_settings' => ['enabled' => false]]);
        $token = $this->postJson('/v1/auth/login', ['phone' => $user->phone, 'password' => 'test-mobile-password'])
            ->assertOk()->json('accessToken');
        $this->withToken($token)->postJson('/v1/me/devices', ['token' => self::DEVICE, 'platform' => 'android', 'language' => 'en'])->assertNoContent();

        Http::preventStrayRequests();
        Http::fake([
            self::OAUTH => Http::response(['access_token' => 'fake-oauth-token', 'expires_in' => 3600]),
            self::SEND => Http::sequence()
                ->pushStatus(429, ['Retry-After' => '75'])
                ->push(['name' => 'projects/travelgo-test/messages/1'])
                ->push(['error' => ['details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404),
        ]);

        DB::transaction(fn () => app(MobileNotifications::class)->security($user, 'password_changed'));
        $notificationId = DB::table('notifications')->value('id');
        $this->runWorker();
        $this->assertDatabaseHas('jobs', ['queue' => 'mobile-push', 'attempts' => 1]);
        $this->assertGreaterThanOrEqual(now()->timestamp + 74, DB::table('jobs')->value('available_at'));

        $this->travel(76)->seconds();
        $this->runWorker();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::SEND
            && $request['message']['token'] === self::DEVICE && $request['message']['data']['id'] === $notificationId
            && $request['message']['notification']['title'] === 'Password changed');
        $this->assertDatabaseEmpty('jobs');
        $this->assertNotNull($settings->fresh()->push_accepted_at);

        app(MobileNotifications::class)->security($user, 'phone_changed');
        $this->runWorker();
        $this->assertDatabaseEmpty('mobile_devices');
        $this->assertDatabaseEmpty('failed_jobs');
        Http::assertSentCount(4);
    }

    private function credentials(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);

        return json_encode([
            'type' => 'service_account', 'project_id' => 'travelgo-test',
            'client_email' => 'fcm@travelgo-test.iam.gserviceaccount.com', 'private_key' => $privateKey,
        ], JSON_THROW_ON_ERROR);
    }

    private function runWorker(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'mobile-push', '--once' => true, '--no-interaction' => true])->run();
    }
}
