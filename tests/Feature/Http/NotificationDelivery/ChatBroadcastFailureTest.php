<?php

declare(strict_types=1);

namespace Tests\Feature\Http\NotificationDelivery;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class ChatBroadcastFailureTest extends DeliveryTestCase
{
    private const BROADCAST_WARNING = 'Chat message broadcast failed（チャットメッセージのリアルタイム配信に失敗しました）';

    private const MAIL_WARNING = 'Notification mail delivery failed（通知メールの送信に失敗しました）';

    private const BODY = 'PRIVATE_CHAT_BODY_504';

    #[DataProvider('mailOutcomes')]
    public function test_broadcast_failure_keeps_success_and_does_not_duplicate_delivery(bool $failure): void
    {
        $this->failMail = $failure;
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        $coaches = [$this->assignCoach($certification), $this->assignCoach($certification)];
        foreach ($coaches as $coach) {
            ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $coach->id]);
        }
        $member = ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $student->id,
            'last_read_at' => now()->subDay(),
        ]);

        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logs): void {
            $logs[] = $log;
        });
        $broadcaster = $this->installFailingBroadcaster();
        $broadcastCounts = [];
        Event::listen(MessageSending::class, function () use ($broadcaster, &$broadcastCounts): void {
            $broadcastCounts[] = count($broadcaster->attempts);
        });
        $this->actingAs($student)->post(route('chat.storeMessage', $room), ['body' => self::BODY])
            ->assertRedirect(route('chat.show', $room))
            ->assertSessionHas('success', 'メッセージを送信しました。')
            ->assertSessionMissing('error');

        $message = ChatMessage::sole();
        $this->assertSame($student->id, $message->sender_user_id);
        $this->assertSame($room->id, $message->chat_room_id);
        $this->assertSame(self::BODY, $message->body);
        $this->assertTrue($member->fresh()->last_read_at->gt($member->last_read_at));
        $this->assertSame([['ChatMessageSent', $message->id, 1]], $broadcaster->attempts);
        // 最初のメールが失敗した場合も、最後の送信試行までは Broadcast しない。
        $this->assertNotEmpty($broadcastCounts);
        $this->assertSame(0, max($broadcastCounts));
        $this->assertDelivered('chat_message_received', $room->id, ...$coaches);
        $this->assertSafeWarnings($logs, $message->id);
    }

    private function installFailingBroadcaster(): FailingBroadcaster
    {
        $broadcaster = new FailingBroadcaster;

        // テスト専用の Manager にだけドライバを登録し、例外時も元のインスタンスを戻す。
        $original = app(BroadcastManager::class);
        $settings = config('broadcasting');
        $this->beforeApplicationDestroyed(function () use ($original, $settings): void {
            config(['broadcasting' => $settings]);
            $this->app->instance(BroadcastManager::class, $original);
        });

        $manager = new BroadcastManager($this->app);
        $this->app->instance(BroadcastManager::class, $manager);
        config(['broadcasting.connections.failing' => ['driver' => 'failing']]);
        $manager->extend('failing', fn () => $broadcaster);
        $manager->setDefaultDriver('failing');
        $this->assertSame($broadcaster, $manager->connection());

        return $broadcaster;
    }

    private function assertSafeWarnings(array $logs, string $messageId): void
    {
        $warnings = [];
        foreach ($logs as $log) {
            $record = $log->message.print_r($log->context, true);
            foreach ([self::BODY, '@', 'SYNTHETIC_SECRET_504', 'synthetic_mail_failure'] as $private) {
                $this->assertFalse(str_contains($record, $private), 'ログに非公開情報が含まれています。');
            }
            if (in_array($log->message, [self::BROADCAST_WARNING, self::MAIL_WARNING], true)) {
                $this->assertSame('warning', $log->level);
                $warnings[] = $log->message;
            }
            if ($log->message === self::BROADCAST_WARNING) {
                $this->assertEqualsCanonicalizing(['message_id', 'exception'], array_keys($log->context));
                $this->assertSame($messageId, $log->context['message_id']);
                $this->assertSame(RuntimeException::class, $log->context['exception']);
            }
        }
        $expected = $this->failMail ? [self::MAIL_WARNING, self::BROADCAST_WARNING] : [self::BROADCAST_WARNING];
        $this->assertEqualsCanonicalizing($expected, $warnings);
    }
}
