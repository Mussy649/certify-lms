<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CertificationStatus;
use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotification;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\Notifications\QaThreadPostedNotification;
use App\Services\NotificationLinkResolver;
use App\Services\NotificationRecipientResolver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Symfony\Component\Uid\Ulid;

/**
 * 通知サンプルの元になる、Seeder が作った業務イベントを集める。
 *
 * 実行時刻や経過時間ではなく、データに残る次の特徴で判定するため、いつ再実行しても同じ結果になる。
 * 画面から登録したデータはどれにも当てはまらない。
 *
 * - チャット: 投稿日時がルームの作成より前(ChatSeeder と通知デモの過去日付の履歴)
 * - 面談: 面談日時がレコードの作成より前(MentoringSeeder の過去の面談。予約は未来の日時しかできない)
 * - 質問: QaBoardSeeder の固定 ID。回答はその質問のちょうど 10 / 20 / 30 分後のもの
 *
 * eligible は、本番と同じ Resolver でそのユーザーが受信者になり、遷移先を閲覧できるかを表す。
 *
 * @phpstan-type Candidate array{source: string, at: CarbonInterface, notification: BusinessNotification, eligible: bool}
 */
final class NotificationSeedCandidateCollector
{
    public function __construct(
        private readonly NotificationRecipientResolver $recipientResolver,
        private readonly NotificationLinkResolver $linkResolver,
    ) {}

    /**
     * 種別ごとの候補(それぞれ新しい順)。該当のない種別は空になる。
     *
     * @return array<int, Collection<int, Candidate>>
     */
    public function collect(User $user): array
    {
        $threadIds = $this->seededThreadIds();

        return [
            $this->chats($user),
            $this->replies($user, $threadIds),
            $this->canceledMeetings($user),
            $this->reservedMeetings($user),
            $this->threads($user, $threadIds),
        ];
    }

    /**
     * @return Collection<int, Candidate>
     */
    private function chats(User $user): Collection
    {
        return ChatMessage::query()
            ->where('sender_user_id', '!=', $user->id)
            ->whereHas('chatRoom', fn (Builder $room) => $room
                ->whereColumn('chat_rooms.created_at', '>', 'chat_messages.created_at')
                ->whereHas('members', fn (Builder $member) => $member->where('user_id', $user->id)))
            ->latest()->orderByDesc('id')->get()
            ->toBase()
            ->map(fn (ChatMessage $message) => $this->candidate(
                $user,
                $this->recipientResolver->forChatMessage($message),
                new ChatMessageReceivedNotification($message),
                $message->id,
                $message->created_at,
            ));
    }

    /**
     * @param array<int, string> $threadIds
     *
     * @return Collection<int, Candidate>
     */
    private function replies(User $user, array $threadIds): Collection
    {
        return QaReply::query()
            ->whereIn('qa_thread_id', $threadIds)
            ->whereHas('thread', fn (Builder $thread) => $thread->where('user_id', $user->id))
            ->with('thread')
            ->latest()->orderByDesc('id')->get()
            ->toBase()
            ->filter(fn (QaReply $reply) => in_array(
                $reply->created_at->getTimestamp() - $reply->thread->created_at->getTimestamp(),
                [600, 1200, 1800],
                true,
            ))
            ->values()
            ->map(fn (QaReply $reply) => $this->candidate(
                $user,
                $this->recipientResolver->forQaReply($reply),
                new QaReplyReceivedNotification($reply),
                $reply->id,
                $reply->created_at,
            ));
    }

    /**
     * @param array<int, string> $threadIds
     *
     * @return Collection<int, Candidate>
     */
    private function threads(User $user, array $threadIds): Collection
    {
        // 退会者の質問は投稿者名を表示できないため除く
        return QaThread::query()
            ->whereIn('id', $threadIds)
            ->whereHas('user')
            ->latest()->orderByDesc('id')->get()
            ->toBase()
            ->map(fn (QaThread $thread) => $this->candidate(
                $user,
                $this->recipientResolver->forQaThread($thread),
                new QaThreadPostedNotification($thread),
                $thread->id,
                $thread->created_at,
            ));
    }

    /**
     * 予約日時は面談回数を消費した日時。デモデータには担当外の資格の面談があるため、担当分だけを対象にする。
     *
     * @return Collection<int, Candidate>
     */
    private function reservedMeetings(User $user): Collection
    {
        $assignedIds = $user->coachingCertificationIds();

        return $this->seededMeetings($user)
            ->whereHas('student')
            ->with('enrollment')
            ->latest('scheduled_at')->orderByDesc('id')->get()
            ->toBase()
            ->map(fn (Meeting $meeting) => $this->candidate(
                $user,
                $this->recipientResolver->forMeetingReserved($meeting),
                new MeetingReservedNotification($meeting),
                $meeting->id,
                MeetingQuotaTransaction::query()->find($meeting->meeting_quota_transaction_id)?->occurred_at
                    ?? $meeting->created_at,
                in_array($meeting->enrollment?->certification_id, $assignedIds, true),
            ));
    }

    /**
     * @return Collection<int, Candidate>
     */
    private function canceledMeetings(User $user): Collection
    {
        return $this->seededMeetings($user)
            ->where('status', MeetingStatus::Canceled)
            ->whereNotNull('canceled_at')
            ->latest('canceled_at')->orderByDesc('id')->get()
            ->toBase()
            ->map(fn (Meeting $meeting) => $this->candidate(
                $user,
                $this->recipientResolver->forMeetingCanceled($meeting),
                new MeetingCanceledNotification($meeting),
                $meeting->id,
                $meeting->canceled_at,
            ));
    }

    /**
     * @return Builder<Meeting>
     */
    private function seededMeetings(User $coach): Builder
    {
        return Meeting::query()
            ->where('coach_id', $coach->id)
            ->whereColumn('scheduled_at', '<', 'created_at');
    }

    /**
     * @param Collection<int, User> $recipients
     *
     * @return Candidate
     */
    private function candidate(
        User $user,
        Collection $recipients,
        BusinessNotification $notification,
        string $source,
        CarbonInterface $at,
        bool $allowed = true,
    ): array {
        $eligible = $allowed
            && $recipients->contains('id', $user->id)
            && $this->linkResolver->resolve($user, new DatabaseNotification(['data' => $notification->toArray($user)])) !== null;

        return ['source' => $source, 'at' => $at->copy()->min(now()), 'notification' => $notification, 'eligible' => $eligible];
    }

    /**
     * QaBoardSeeder が公開資格に作る質問の ID(資格 ULID の時刻部 + 固定の識別子)。
     * QaBoardSeeder の採番を変える場合は合わせて直す。
     *
     * @return array<int, string>
     */
    private function seededThreadIds(): array
    {
        return Certification::query()
            ->where('status', CertificationStatus::Published)
            ->pluck('id')
            ->flatMap(function (string $certificationId): array {
                $time = substr((new Ulid($certificationId))->toBinary(), 0, 6);

                return array_map(
                    fn (int $slot) => (string) Ulid::fromBinary(
                        $time.substr(hash('sha256', "qa-board:{$certificationId}:{$slot}", true), 0, 10),
                    ),
                    range(0, 10),
                );
            })
            ->all();
    }
}
