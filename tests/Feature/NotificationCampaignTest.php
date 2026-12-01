<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\TravelGoContent;
use App\Models\User;
use App\Services\NotificationCampaigns;
use App\Support\TravelGoType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationCampaignTest extends TestCase
{
    use RefreshDatabase;

    public function test_scheduled_campaign_respects_audience_and_marketing_consent_and_runs_once(): void
    {
        $this->freezeTime();
        $recipient = User::factory()->create(['phone' => '+12025550154', 'notification_country' => 'UA',
            'language' => 'uk', 'notification_settings' => ['recommendations' => true], 'password' => 'test-mobile-password']);
        User::factory()->create(['phone' => '+12025550155', 'notification_country' => 'UA']);
        User::factory()->create(['phone' => '+12025550156', 'notification_country' => 'PL',
            'notification_settings' => ['recommendations' => true]]);
        User::factory()->create(['phone' => '+12025550157', 'notification_country' => 'UA', 'blocked_at' => now(),
            'notification_settings' => ['recommendations' => true]]);
        $request = [
            'category' => 'recommendations', 'title' => ['en' => 'Discover a new city', 'uk' => 'Відкрийте нове місто'],
            'body' => ['en' => 'See what is new.'], 'audience' => ['type' => 'country', 'value' => 'UA'],
            'link' => ['type' => 'city', 'id' => 'kyiv'], 'sendAt' => now()->addMinute()->toISOString(),
        ];
        $reader = AdminUser::factory()->create(['permissions' => ['notifications.view']]);
        $this->actingAs($reader, 'admin')->postJson('/admin/v1/notifications', $request)->assertForbidden();
        $sender = AdminUser::factory()->create(['permissions' => ['notifications.view', 'notifications.create']]);
        $this->actingAs($sender, 'admin')->get('/admin/notifications')->assertOk()->assertSee('Новая рассылка');
        $id = $this->postJson('/admin/v1/notifications', $request)->assertCreated()->json('id');

        app(NotificationCampaigns::class)->dispatchDue();
        $this->assertDatabaseEmpty('notifications');
        $this->travel(2)->minutes();
        app(NotificationCampaigns::class)->dispatchDue();
        app(NotificationCampaigns::class)->dispatchDue();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $recipient->id, 'notification_campaign_id' => $id]);

        $token = $this->postJson('/v1/auth/login', ['phone' => $recipient->phone, 'password' => 'test-mobile-password'])
            ->assertOk()->json('accessToken');
        $notification = $this->withToken($token)->getJson('/v1/me/notifications', ['Accept-Language' => 'uk'])->assertOk()
            ->assertJsonPath('items.0.title', 'Відкрийте нове місто')->assertJsonPath('items.0.body', 'See what is new.')
            ->assertJsonPath('items.0.link.id', 'kyiv')->json('items.0.id');
        $this->postJson('/v1/me/notifications/'.$notification.'/read')->assertNoContent();
        $this->getJson('/admin/v1/notifications')->assertOk()
            ->assertJsonPath('data.0.sentCount', 1)->assertJsonPath('data.0.readCount', 1);
    }

    public function test_saved_route_update_creates_a_notification_only_for_the_users_who_saved_it(): void
    {
        $route = TravelGoContent::factory()->create(['type' => TravelGoType::Route, 'country_code' => null]);
        $follower = User::factory()->create(['phone' => '+12025550154']);
        User::factory()->create(['phone' => '+12025550155']);
        DB::table('travelgo_saved_routes')->insert(['user_id' => $follower->id, 'route_id' => $route->id, 'created_at' => now()]);

        app(NotificationCampaigns::class)->routeUpdated($route);
        app(NotificationCampaigns::class)->dispatchDue();

        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $follower->id]);
    }
}
