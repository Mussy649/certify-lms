<?php

declare(strict_types=1);

namespace App\UseCases\Chat;

use App\Events\ChatMessageSent;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\User;
use App\Services\NotificationDispatchService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ChatRoom にメッセージを INSERT し、送信者の既読時刻を更新したうえで Broadcast を発火する Action。
 *
 * - INSERT 後、ChatMessage::booted() が `chat_rooms.last_message_at` を denormalize 更新する
 * - 送信者自身の `ChatMember.last_read_at = now()` を UPDATE(自分のメッセージは未読としてカウントしない)
 * - 同じトランザクション内でアプリ内通知を保存する(メールはコミット後に送られる)
 * - 通信失敗が DB 整合性に波及しないよう Pusher Broadcast は `DB::afterCommit()` で送る
 * - Broadcast の失敗は記録だけして送信成功とする(再試行はしない)
 * - 担当コーチ未割当の判定は Controller 側で実施済(`CertificationCoachNotAssignedForChatException` 振り分け)
 */
final class StoreMessageAction
{
    public function __construct(
        private readonly NotificationDispatchService $notificationDispatcher,
    ) {}

    /**
     * @param array{body: string} $validated
     */
    public function __invoke(User $sender, ChatRoom $room, array $validated): ChatMessage
    {
        return DB::transaction(function () use ($sender, $room, $validated) {
            $message = ChatMessage::create([
                'chat_room_id' => $room->id,
                'sender_user_id' => $sender->id,
                'body' => $validated['body'],
            ]);

            ChatMember::query()
                ->where('chat_room_id', $room->id)
                ->where('user_id', $sender->id)
                ->update(['last_read_at' => now()]);

            // Broadcast が失敗してもメールが送られるように、Broadcast の afterCommit より前に登録する
            $this->notificationDispatcher->chatMessageSent($message);

            DB::afterCommit(function () use ($message): void {
                $this->broadcastMessage($message);
            });

            return $message;
        });
    }

    /**
     * コミット後に呼ぶため、失敗しても保存済みのメッセージと通知は取り消せない。例外は外へ出さない。
     * 例外のメッセージは本文などを含み得るため、クラス名だけを記録する。
     */
    private function broadcastMessage(ChatMessage $message): void
    {
        try {
            // 戻り値の PendingBroadcast が文の終わりで破棄される時点で送信されるため、変数に保持しない
            broadcast(new ChatMessageSent($message->load('sender')))->toOthers();
        } catch (Throwable $e) {
            Log::warning('Chat message broadcast failed（チャットメッセージのリアルタイム配信に失敗しました）', [
                'message_id' => $message->id,
                'exception' => $e::class,
            ]);
        }
    }
}
