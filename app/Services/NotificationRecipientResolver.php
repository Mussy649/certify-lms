<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\CertificationCoachAssignment;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * 業務イベントごとに通知の受信者を決める Service。
 *
 * 業務上の立場(担当コーチ、受講生本人、面談の当事者)だけでなく、現在のロールがその立場と一致することも確認する。
 * どのイベントでも、利用中(in_progress)で論理削除されていないユーザーに限り、操作者本人は除く。
 * ロールを Coach / Student に指定するため、管理者は含まれない。
 *
 * 受信者はイベントごとに 1 クエリで取得するため、同じユーザーが重複することはない。
 */
final class NotificationRecipientResolver
{
    /**
     * 現在の担当かつルーム参加中のコーチと、受講登録の本人である受講生。送信者は除く。
     * 受講登録が削除されたルームは受信者なし。
     *
     * @return Collection<int, User>
     */
    public function forChatMessage(ChatMessage $message): Collection
    {
        $message->loadMissing('chatRoom.enrollment');
        $enrollment = $message->chatRoom?->enrollment;

        if ($enrollment === null) {
            return new Collection;
        }

        return $this->activeUsers($message->sender_user_id)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $coach) => $coach
                    ->where('role', UserRole::Coach)
                    ->whereIn('id', $this->assignedCoachIds($enrollment->certification_id))
                    ->whereIn('id', ChatMember::query()
                        ->where('chat_room_id', $message->chat_room_id)
                        ->select('user_id')))
                ->orWhere(fn (Builder $student) => $student
                    ->where('role', UserRole::Student)
                    ->whereKey($enrollment->user_id)))
            ->get();
    }

    /**
     * 対象資格を現在担当しているコーチ。
     *
     * @return Collection<int, User>
     */
    public function forQaThread(QaThread $thread): Collection
    {
        return $this->activeUsers($thread->user_id)
            ->where('role', UserRole::Coach)
            ->whereIn('id', $this->assignedCoachIds($thread->certification_id))
            ->get();
    }

    /**
     * 質問を投稿した受講生本人。
     *
     * @return Collection<int, User>
     */
    public function forQaReply(QaReply $reply): Collection
    {
        $reply->loadMissing('thread');

        return $this->activeUsers($reply->user_id)
            ->where('role', UserRole::Student)
            ->whereKey($reply->thread->user_id)
            ->get();
    }

    /**
     * 予約されたコーチ。操作者は予約した受講生。
     *
     * @return Collection<int, User>
     */
    public function forMeetingReserved(Meeting $meeting): Collection
    {
        return $this->activeUsers($meeting->student_id)
            ->where('role', UserRole::Coach)
            ->whereKey($meeting->coach_id)
            ->get();
    }

    /**
     * キャンセルした人の相手方。当事者は面談の student_id / coach_id で判定し、資格の現在の担当かどうかは問わない。
     * キャンセルした人が当事者でない場合は受信者なし。
     *
     * @return Collection<int, User>
     */
    public function forMeetingCanceled(Meeting $meeting): Collection
    {
        [$role, $recipientId] = match ($meeting->canceled_by_user_id) {
            $meeting->student_id => [UserRole::Coach, $meeting->coach_id],
            $meeting->coach_id => [UserRole::Student, $meeting->student_id],
            default => [null, null],
        };

        if ($role === null) {
            return new Collection;
        }

        return $this->activeUsers($meeting->canceled_by_user_id)
            ->where('role', $role)
            ->whereKey($recipientId)
            ->get();
    }

    /**
     * @return Builder<User>
     */
    private function activeUsers(string $actorId): Builder
    {
        return User::query()
            ->whereKeyNot($actorId)
            ->where('status', UserStatus::InProgress);
    }

    /**
     * 資格を現在担当している割当のユーザー ID を返すサブクエリ。
     *
     * @return Builder<CertificationCoachAssignment>
     */
    private function assignedCoachIds(string $certificationId): Builder
    {
        return CertificationCoachAssignment::query()
            ->where('certification_id', $certificationId)
            ->whereNull('unassigned_at')
            ->select('user_id');
    }
}
