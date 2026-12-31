<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Notification\NotificationPersistenceException;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotification;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\Notifications\QaThreadPostedNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Throwable;

/**
 * 業務イベントの通知を生成して配信する Service。受信者の判定は NotificationRecipientResolver が担う。
 *
 * 呼び出し元の業務トランザクション内で呼ぶ(外で呼ぶと LogicException)。アプリ内通知はその場で保存し、
 * メールはコミットの成功後に同期送信する(ロールバックした場合は送らない)。
 */
final class NotificationDispatchService
{
    public function __construct(
        private readonly NotificationRecipientResolver $recipientResolver,
    ) {}

    public function chatMessageSent(ChatMessage $message): void
    {
        $this->dispatch(
            $this->recipientResolver->forChatMessage($message),
            new ChatMessageReceivedNotification($message),
        );
    }

    public function qaThreadPosted(QaThread $thread): void
    {
        $this->dispatch(
            $this->recipientResolver->forQaThread($thread),
            new QaThreadPostedNotification($thread),
        );
    }

    public function qaReplyPosted(QaReply $reply): void
    {
        $this->dispatch(
            $this->recipientResolver->forQaReply($reply),
            new QaReplyReceivedNotification($reply),
        );
    }

    public function meetingReserved(Meeting $meeting): void
    {
        $this->dispatch(
            $this->recipientResolver->forMeetingReserved($meeting),
            new MeetingReservedNotification($meeting),
        );
    }

    /**
     * @param Meeting $meeting canceled_by_user_id を設定済みであること
     */
    public function meetingCanceled(Meeting $meeting): void
    {
        // キャンセル前に読み込まれた関連が残っていても、操作者を取り直す
        $meeting->load('canceledBy');

        $this->dispatch(
            $this->recipientResolver->forMeetingCanceled($meeting),
            new MeetingCanceledNotification($meeting),
        );
    }

    /**
     * @param Collection<int, User> $recipients
     *
     * @throws LogicException 業務トランザクションの外で呼ばれた
     * @throws NotificationPersistenceException アプリ内通知を保存できない
     */
    private function dispatch(Collection $recipients, BusinessNotification $notification): void
    {
        $this->ensureInTransaction();

        if ($recipients->isEmpty()) {
            return;
        }

        foreach ($recipients as $recipient) {
            $this->storeInApp($recipient, $notification);
        }

        DB::afterCommit(function () use ($recipients, $notification): void {
            foreach ($recipients as $recipient) {
                $this->sendMail($recipient, $notification);
            }
        });
    }

    /**
     * トランザクションがないと、途中で保存に失敗したときに一部の受信者の通知だけが残る。
     * database 通知は受信者(User)の接続に保存されるため、その接続を確認する。
     * 呼び出し方の誤りなので、保存失敗の NotificationPersistenceException とは区別する。
     */
    private function ensureInTransaction(): void
    {
        if ((new User)->getConnection()->transactionLevel() === 0) {
            throw new LogicException(
                'NotificationDispatchService must be called inside a database transaction（通知の配信は業務トランザクション内で呼び出してください）',
            );
        }
    }

    private function storeInApp(User $recipient, BusinessNotification $notification): void
    {
        try {
            Notification::sendNow($recipient, clone $notification, ['database']);
        } catch (Throwable $e) {
            Log::error(
                'Notification database save failed（通知のデータベース保存に失敗しました）',
                $this->logContext($recipient, $notification, $e),
            );

            throw new NotificationPersistenceException;
        }
    }

    /**
     * 業務データとアプリ内通知は保存済みのため、失敗は記録だけして次の受信者へ進む。
     */
    private function sendMail(User $recipient, BusinessNotification $notification): void
    {
        try {
            Notification::sendNow($recipient, clone $notification, ['mail']);
        } catch (Throwable $e) {
            Log::warning(
                'Notification mail delivery failed（通知メールの送信に失敗しました）',
                $this->logContext($recipient, $notification, $e),
            );
        }
    }

    /**
     * 例外のメッセージはメールアドレスや SQL のバインド値を含むため、クラス名だけを記録する。
     *
     * @return array{user_id: string, notification_type: string, exception: class-string<Throwable>}
     */
    private function logContext(User $recipient, BusinessNotification $notification, Throwable $e): array
    {
        return [
            'user_id' => $recipient->id,
            'notification_type' => $notification->notificationType(),
            'exception' => $e::class,
        ];
    }
}
