<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ChatRoom;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Gate;

/**
 * 通知の遷移先を、遷移する時点の権限で決める Service。
 *
 * 通知には URL やルート名を保存せず、種別ごとに固定のルートへ対象 ID を渡して組み立てる。
 * 保存内容によって外部 URL へ移動することはない。
 */
final class NotificationLinkResolver
{
    /**
     * @return ?string 未知の種別、対象の削除、閲覧権限がない場合は null
     */
    public function resolve(User $user, DatabaseNotification $notification): ?string
    {
        $type = $notification->data['notification_type'] ?? null;
        $resourceId = $notification->data['resource_id'] ?? null;

        if (! is_string($resourceId)) {
            return null;
        }

        return match ($type) {
            'chat_message_received' => $this->chatUrl($user, $resourceId),
            'qa_thread_posted', 'qa_reply_received' => $this->qaThreadUrl($user, $resourceId),
            'meeting_reserved', 'meeting_canceled' => $this->meetingUrl($user, $resourceId),
            default => null,
        };
    }

    /**
     * ChatRoomPolicy は参加レコードの有無だけを見るため、利用状態、受講登録の削除、
     * コーチの担当解除はここで確認する。
     */
    private function chatUrl(User $user, string $roomId): ?string
    {
        $room = ChatRoom::query()->with('enrollment.certification')->find($roomId);

        if ($room?->enrollment === null
            || $user->status !== UserStatus::InProgress
            || ! Gate::forUser($user)->allows('view', $room)) {
            return null;
        }

        if ($user->role === UserRole::Coach
            && ! $room->enrollment->certification?->coaches()->whereKey($user->id)->exists()) {
            return null;
        }

        return route('chat.show', $room);
    }

    private function qaThreadUrl(User $user, string $threadId): ?string
    {
        $thread = QaThread::query()->with('certification')->find($threadId);

        if ($thread === null || ! Gate::forUser($user)->allows('view', $thread)) {
            return null;
        }

        return route('qa-board.show', $thread);
    }

    private function meetingUrl(User $user, string $meetingId): ?string
    {
        $meeting = Meeting::query()->find($meetingId);

        if ($meeting === null || ! Gate::forUser($user)->allows('view', $meeting)) {
            return null;
        }

        return route('meetings.show', $meeting);
    }
}
