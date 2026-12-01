<?php

namespace App\Services;

use App\Models\IntegrationSetting;
use App\Models\TravelGoContent;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationCampaigns
{
    public function __construct(private readonly MobileNotifications $notifications) {}

    public function create(string $category, array $title, array $body, array $audience, ?array $link, Carbon $sendAt, ?int $adminId): string
    {
        $id = (string) Str::uuid();
        DB::table('notification_campaigns')->insert([
            'id' => $id, 'admin_user_id' => $adminId, 'category' => $category, 'send_at' => $sendAt,
            'title' => json_encode($title, JSON_THROW_ON_ERROR), 'body' => json_encode($body, JSON_THROW_ON_ERROR),
            'audience' => json_encode($audience, JSON_THROW_ON_ERROR), 'link' => json_encode($link, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function routeUpdated(TravelGoContent $route): void
    {
        if (! DB::table('travelgo_saved_routes')->where('route_id', $route->id)->exists()) {
            return;
        }

        $this->create('routes', [
            'uk' => 'Збережений маршрут оновлено', 'en' => 'Saved route updated', 'de' => 'Gespeicherte Route aktualisiert',
            'es' => 'Ruta guardada actualizada', 'fr' => 'Itinéraire enregistré mis à jour',
        ], [
            'uk' => 'У маршруті, який ви зберегли, є зміни.', 'en' => 'A route you saved has changed.',
            'de' => 'Eine deiner gespeicherten Routen wurde geändert.', 'es' => 'Ha cambiado una de tus rutas guardadas.',
            'fr' => 'Un itinéraire que vous avez enregistré a été modifié.',
        ], ['type' => 'savedRoute', 'value' => $route->id], ['type' => 'route', 'id' => $route->mobileKey()], now(), null);
    }

    public function dispatchDue(): void
    {
        $due = DB::table('notification_campaigns')->whereNull('completed_at')->where('send_at', '<=', now())
            ->orderBy('updated_at')->orderBy('send_at')->orderBy('id')->limit(10)->pluck('id');
        $pushEnabled = IntegrationSetting::query()->where('provider', 'firebase')->where('push_enabled', true)->whereNotNull('api_key')->exists();

        foreach ($due as $id) {
            DB::transaction(fn () => $this->dispatchBatch($id, $pushEnabled), attempts: 3);
        }
    }

    private function dispatchBatch(string $id, bool $pushEnabled): void
    {
        $batchSize = 250;
        $campaign = DB::table('notification_campaigns')->where('id', $id)->whereNull('completed_at')
            ->where('send_at', '<=', now())->lockForUpdate()->first();
        if ($campaign === null) {
            return;
        }

        $audience = json_decode($campaign->audience, true, flags: JSON_THROW_ON_ERROR);
        $query = User::query()->whereNotNull('phone')->whereNull('blocked_at')->where('id', '>', $campaign->last_user_id)
            ->where('created_at', '<=', $campaign->send_at);
        match ($audience['type']) {
            'country' => $query->where('notification_country', $audience['value']),
            'language' => $query->where('language', $audience['value']),
            'savedRoute' => $query->whereIn('id', DB::table('travelgo_saved_routes')->where('route_id', $audience['value'])->select('user_id')),
            default => $query,
        };
        $users = $query->orderBy('id')->limit($batchSize)->lockForUpdate()->get(['id', 'notification_settings']);
        $time = now();
        $data = json_encode([
            'category' => $campaign->category, 'title' => json_decode($campaign->title, true, flags: JSON_THROW_ON_ERROR),
            'body' => json_decode($campaign->body, true, flags: JSON_THROW_ON_ERROR), 'link' => json_decode($campaign->link, true, flags: JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR);

        $recipients = $users->filter(fn (User $user): bool => $campaign->category !== 'recommendations' || $this->notifications->allowed($user, 'recommendations'));
        $rows = [];
        foreach ($recipients as $user) {
            $rows[$user->id] = [
                'id' => (string) Str::uuid(), 'notification_campaign_id' => $id, 'type' => 'campaign',
                'notifiable_id' => $user->id, 'notifiable_type' => $user->getMorphClass(),
                'data' => $data, 'created_at' => $time, 'updated_at' => $time,
            ];
        }
        if ($rows !== []) {
            DB::table('notifications')->insert(array_values($rows));
        }
        if ($pushEnabled) {
            $devices = DB::table('mobile_devices')->whereIn('user_id', array_keys($rows))->get(['id', 'user_id'])->groupBy('user_id');
            foreach ($recipients as $user) {
                if ($this->notifications->allowed($user, $campaign->category) && isset($devices[$user->id])) {
                    $this->notifications->queuePush($user, $rows[$user->id]['id'], enabled: true, deviceIds: $devices[$user->id]->pluck('id')->all());
                }
            }
        }

        DB::table('notification_campaigns')->where('id', $id)->update([
            'last_user_id' => $users->last()?->id ?? $campaign->last_user_id,
            'sent_count' => $campaign->sent_count + count($rows),
            'completed_at' => $users->count() < $batchSize ? $time : null,
            'updated_at' => $time,
        ]);
    }
}
