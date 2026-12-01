<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\MobileSession;
use App\Services\MobileAuth;
use App\Services\MobileNotifications;
use App\Support\CatalogCursor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NotificationController extends Controller
{
    private const array TOKEN = ['required', 'string', 'min:16', 'max:4096', 'regex:/\A[A-Za-z0-9_.:\-]+\z/'];

    public function __construct(private readonly MobileAuth $auth, private readonly MobileNotifications $notifications) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->session($request)->user;
        $input = $request->validate(['limit' => ['sometimes', 'integer', 'between:1,100'], 'cursor' => ['nullable', 'string', 'max:1024']]);
        $language = filled($request->header('Accept-Language')) ? CatalogController::language($request) : $user->language;
        $scope = 'notifications:'.$user->public_id;
        $cursor = CatalogCursor::decode($input['cursor'] ?? null, $scope, 1);

        $query = $this->notifications->inbox($user);
        if ($cursor !== null) {
            [[$timestamp], $id] = $cursor;
            $created = now()->setTimestamp($timestamp);
            $query->where(fn ($query) => $query->where('created_at', '<', $created)->orWhere(
                fn ($query) => $query->where('created_at', $created)->where('id', '<', $id),
            ));
        }

        $limit = (int) ($input['limit'] ?? 20);
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $items = $page->take($limit);
        $last = $items->last();

        return $this->json([
            'items' => $items->map(fn (DatabaseNotification $item): array => [
                'id' => $item->id,
                'category' => $item->data['category'],
                'createdAt' => $item->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
                'read' => $item->read_at !== null,
                'link' => $item->data['link'] ?? null,
            ] + $this->notifications->content($item->data, $language))->all(),
            'nextCursor' => $page->count() > $limit ? CatalogCursor::encode($scope, [$last->created_at->timestamp], $last->id) : null,
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return $this->json(['count' => $this->notifications->inbox($this->session($request)->user)->whereNull('read_at')->count()]);
    }

    public function read(Request $request, string $id): Response
    {
        $session = $this->session($request);
        DB::transaction(function () use ($session, $id): void {
            $user = $this->auth->lockUser($session);
            $item = $this->notifications->inbox($user)->whereKey($id)->firstOrFail();
            $item->markAsRead();
        });

        return response()->noContent();
    }

    public function readAll(Request $request): Response
    {
        $session = $this->session($request);
        DB::transaction(function () use ($session): void {
            $user = $this->auth->lockUser($session);
            $this->notifications->inbox($user)->whereNull('read_at')->update(['read_at' => now()]);
        });

        return response()->noContent();
    }

    public function settings(Request $request): JsonResponse
    {
        return $this->json($this->notifications->settings($this->session($request)->user));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $session = $this->session($request);
        if (array_diff_key($request->all(), MobileNotifications::DEFAULTS) !== []) {
            throw ValidationException::withMessages(['settings' => 'Unknown notification setting.']);
        }
        $rules = array_fill_keys(array_keys(MobileNotifications::DEFAULTS), ['sometimes', 'required', 'boolean']);
        $data = $request->validate($rules);
        $settings = DB::transaction(function () use ($session, $data): array {
            $user = $this->auth->lockUser($session);
            $user->notification_settings = array_replace($this->notifications->settings($user), array_map('boolval', $data));
            $user->save();

            return $this->notifications->settings($user);
        });

        return $this->json($settings);
    }

    public function registerDevice(Request $request): Response
    {
        $session = $this->session($request);
        $data = $request->validate([
            'token' => self::TOKEN, 'platform' => ['required', Rule::in(['android', 'ios'])],
            'language' => ['required', Rule::in(MobileNotifications::LANGUAGES)], 'installationId' => ['nullable', 'uuid'],
        ]);

        DB::transaction(function () use ($session, $data): void {
            $user = $this->auth->lockUser($session);
            $this->notifications->registerDevice($user, $session, $data['token'], $data['platform'], $data['language'], $data['installationId'] ?? null);
        }, attempts: 3);

        return response()->noContent();
    }

    public function removeDevice(Request $request): Response
    {
        $session = $this->session($request);
        $data = $request->validate(['token' => self::TOKEN]);
        DB::transaction(function () use ($session, $data): void {
            $this->auth->lockUser($session);
            $this->notifications->removeDevice($session, $data['token']);
        });

        return response()->noContent();
    }

    private function session(Request $request): MobileSession
    {
        return $this->auth->authenticate($request->bearerToken());
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
