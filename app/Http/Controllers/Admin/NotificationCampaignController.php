<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\MobileNotifications;
use App\Services\NotificationCampaigns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class NotificationCampaignController extends Controller
{
    public const array PERMISSIONS = [
        'notifications.view' => 'Просмотр рассылок',
        'notifications.create' => 'Создание рассылок',
    ];

    private const array CATEGORIES = ['cities', 'routes', 'appUpdates', 'recommendations'];

    public function index(Request $request): View|JsonResponse
    {
        $campaigns = DB::table('notification_campaigns')->select('notification_campaigns.*')
            ->selectSub(DB::table('notifications')->selectRaw('count(*)')->whereColumn('notification_campaign_id', 'notification_campaigns.id')
                ->whereNotNull('read_at'), 'read_count')
            ->orderByDesc('created_at')->orderByDesc('id')->paginate(25);
        $campaigns->through(fn (object $row): array => $this->item($row));
        if ($request->is('admin/v1/*')) {
            return response()->json($campaigns);
        }

        return view('admin.notifications.index', ['campaigns' => $campaigns, 'languages' => MobileNotifications::LANGUAGES]);
    }

    public function store(Request $request, NotificationCampaigns $campaigns): JsonResponse|RedirectResponse
    {
        $languages = implode(',', MobileNotifications::LANGUAGES);
        $data = $request->validate([
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'title' => ['required', 'array:'.$languages],
            'title.*' => ['nullable', 'string', 'max:120'],
            'title.en' => ['required', 'string', 'max:120'],
            'body' => ['required', 'array:'.$languages],
            'body.*' => ['nullable', 'string', 'max:4000'],
            'body.en' => ['required', 'string', 'max:4000'],
            'link' => ['nullable', 'array:type,id'],
            'link.type' => ['nullable', Rule::in(['city', 'route', 'guide', 'appStore'])],
            'link.id' => ['nullable', 'required_with:link.type', 'string', 'max:160', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'audience' => ['required', 'array:type,value'],
            'audience.type' => ['required', Rule::in(['all', 'country', 'language'])],
            'audience.value' => match ($request->input('audience.type')) {
                'language' => ['required', Rule::in(MobileNotifications::LANGUAGES)],
                'country' => ['required', 'string', 'regex:/\A[A-Z]{2}\z/'],
                default => ['nullable', 'prohibited'],
            },
            'sendAt' => ['nullable', 'date'],
        ]);

        $audience = $data['audience'];
        $link = filled($data['link']['type'] ?? null) ? $data['link'] : null;
        $sendAt = isset($data['sendAt']) ? Carbon::parse($data['sendAt'], 'UTC')->utc() : now();
        $id = $campaigns->create($data['category'], $data['title'], $data['body'], $audience, $link, $sendAt, $request->user('admin')->id);

        return $request->is('admin/v1/*') ? response()->json(['id' => $id], 201)
            : to_route('admin.notifications.index')->with('status', 'Рассылка поставлена в очередь.');
    }

    private function item(object $row): array
    {
        return [
            'id' => $row->id,
            'category' => $row->category,
            'title' => json_decode($row->title, true, flags: JSON_THROW_ON_ERROR),
            'body' => json_decode($row->body, true, flags: JSON_THROW_ON_ERROR),
            'audience' => json_decode($row->audience, true, flags: JSON_THROW_ON_ERROR),
            'link' => json_decode($row->link ?? 'null', true, flags: JSON_THROW_ON_ERROR),
            'sendAt' => Carbon::parse($row->send_at)->utc()->toISOString(),
            'completedAt' => $row->completed_at === null ? null : Carbon::parse($row->completed_at)->utc()->toISOString(),
            'sentCount' => (int) $row->sent_count,
            'readCount' => (int) $row->read_count,
        ];
    }
}
