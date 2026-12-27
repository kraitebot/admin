<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MarkNotificationsReadRequest;
use App\Http\Requests\Api\V1\NotificationHistoryRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\AppPushDevice;
use Kraite\Core\Models\NotificationLog;

final class NotificationController extends Controller
{
    private const PAGE_SIZE = 30;

    private const NOTIFICATION_COLUMNS = [
        'id',
        'uuid',
        'canonical',
        'status',
        'sent_at',
        'opened_at',
        'content_dump',
    ];

    public function __invoke(NotificationHistoryRequest $request): JsonResponse
    {
        $history = $this->historyFor((int) $request->user()->id);
        $unreadCount = (clone $history)->whereNull('opened_at')->count();
        $notifications = (clone $history)
            ->select(self::NOTIFICATION_COLUMNS)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->cursorPaginate(self::PAGE_SIZE);
        $pendingNotification = $this->pendingNotificationFor($history, $unreadCount, collect($notifications->items()));

        return response()->json([
            'data' => [
                'notifications' => collect($notifications->items())
                    ->map(fn (NotificationLog $log): array => $this->serialize($log))
                    ->values(),
                'unread_count' => $unreadCount,
                'pending_notification' => $pendingNotification ? $this->serialize($pendingNotification) : null,
                'next_cursor' => $notifications->nextCursor()?->encode(),
            ],
        ]);
    }

    public function markRead(MarkNotificationsReadRequest $request): JsonResponse
    {
        $eventIds = array_values($request->validated('event_ids'));
        $userId = (int) $request->user()->id;

        $unreadCount = DB::transaction(fn (): int => $this->markReadAndSync($eventIds, $userId));

        return response()->json([
            'data' => [
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    /** @return Builder<NotificationLog> */
    private function historyFor(int $userId): Builder
    {
        return NotificationLog::query()
            ->where('user_id', $userId)
            ->where('channel', 'app');
    }

    /**
     * The single unread event, taken from the page already read when it is there.
     *
     * @param  Builder<NotificationLog>  $history
     * @param  Collection<int, NotificationLog>  $page
     */
    private function pendingNotificationFor(Builder $history, int $unreadCount, Collection $page): ?NotificationLog
    {
        if ($unreadCount !== 1) {
            return null;
        }

        return $page->first(fn (NotificationLog $log): bool => $log->opened_at === null)
            ?? (clone $history)
                ->whereNull('opened_at')
                ->select(self::NOTIFICATION_COLUMNS)
                ->first();
    }

    /** @param list<string> $eventIds */
    private function markReadAndSync(array $eventIds, int $userId): int
    {
        $this->markMatchingNotificationsRead($eventIds, $userId);
        $count = $this->historyFor($userId)->whereNull('opened_at')->count();

        AppPushDevice::query()
            ->active()
            ->where('user_id', $userId)
            ->update(['unread_count' => $count]);

        return $count;
    }

    /** @param list<string> $eventIds */
    private function markMatchingNotificationsRead(array $eventIds, int $userId): void
    {
        // Matched here rather than in SQL: the app sends back the id it was
        // served, which is the row's own uuid when the stored content has none
        // or is not readable JSON.
        $matching = $this->historyFor($userId)
            ->whereNull('opened_at')
            ->select(['id', 'uuid', 'content_dump'])
            ->lazyById()
            ->filter(fn (NotificationLog $log): bool => in_array($this->identifierFor($log), $eventIds, true))
            ->map(fn (NotificationLog $log): int => $log->id)
            ->values()
            ->all();

        $this->historyFor($userId)
            ->whereIn('id', $matching)
            ->update(['opened_at' => now()]);
    }

    private function identifierFor(NotificationLog $log): string
    {
        return $this->stringValue(Arr::get($this->contentFor($log), 'id')) ?? $log->uuid;
    }

    /** @return array<mixed> */
    private function contentFor(NotificationLog $log): array
    {
        $content = json_decode($log->content_dump ?? '{}', associative: true);

        return is_array($content) ? $content : [];
    }

    /**
     * @return array{id: string, canonical: string, title: string, body: string, severity: string, status: string, is_read: bool, sent_at: string|null}
     */
    private function serialize(NotificationLog $log): array
    {
        $content = $this->contentFor($log);

        return [
            'id' => $this->identifierFor($log),
            'canonical' => $log->canonical,
            'title' => $this->stringValue(Arr::get($content, 'title')) ?? 'Kraite notification',
            'body' => $this->stringValue(Arr::get($content, 'pushoverMessage'))
                ?? $this->stringValue(Arr::get($content, 'message'))
                ?? '',
            'severity' => $this->stringValue(Arr::get($content, 'severity')) ?? 'info',
            'status' => $log->status,
            'is_read' => $log->opened_at !== null,
            'sent_at' => $log->sent_at?->toIso8601String(),
        ];
    }

    private function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
