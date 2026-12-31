<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\QaThread;
use App\Models\User;
use Closure;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

class DispatchExclusionsTest extends DispatchTestCase
{
    public static function excludedRecipients(): iterable
    {
        foreach (['chat coach', 'chat student', 'question', 'reply', 'reservation', 'cancel coach', 'cancel student'] as $case) {
            foreach (['admin', 'invited', 'graduated', 'withdrawn', 'deleted'] as $reason) {
                yield "$case / $reason" => [$case, $reason];
            }
        }

        // 担当履歴だけでは現在のコーチ権限を保証できない。
        yield 'chat coach / now student' => ['chat coach', 'student'];
        yield 'question / now student' => ['question', 'student'];
    }

    #[DataProvider('excludedRecipients')]
    public function test_recipient_must_still_have_eligible_role_and_status(string $case, string $reason): void
    {
        Notification::fake();
        [$recipient, $dispatch] = $this->scenario($case);

        match ($reason) {
            'admin', 'student' => $recipient->update(['role' => UserRole::from($reason)]),
            'deleted' => $recipient->delete(),
            default => $recipient->update(['status' => UserStatus::from($reason)]),
        };

        DB::transaction($dispatch);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
        $this->assertCount(0, $this->outbox->messages());
    }

    public static function roleChanges(): iterable
    {
        yield 'reservation coach to student' => ['reservation', UserRole::Student, null];
        yield 'canceled meeting coach to student' => ['cancel coach', UserRole::Student, null];
        yield 'question owner to coach' => ['reply', UserRole::Coach, null];
        yield 'canceled meeting student to coach' => ['cancel student', UserRole::Coach, null];
        yield 'chat student to coach' => ['chat student', UserRole::Coach, 'chat_message_received'];
        yield 'chat coach to student' => ['chat coach', UserRole::Student, 'chat_message_received'];
        yield 'question coach to student' => ['question', UserRole::Student, 'qa_thread_posted'];
    }

    #[DataProvider('roleChanges')]
    public function test_role_mismatch_excludes_only_that_recipient_from_both_channels(
        string $case,
        UserRole $newRole,
        ?string $otherType,
    ): void {
        $other = $otherType === null ? null : User::factory()->coach()->create();
        [$recipient, $dispatch] = $this->scenario($case, $other);
        $this->assertNotSame($newRole, $recipient->role);
        $recipient->update(['role' => $newRole]);
        $this->assertSame($newRole, $recipient->fresh()->role);

        $attempts = [];
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$attempts): void {
            $attempts[] = [$event->notifiable->id, $event->channel];
        });
        $addresses = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$addresses): void {
            $mail = $event->message;
            foreach ([...$mail->getTo(), ...$mail->getCc(), ...$mail->getBcc()] as $address) {
                $addresses[] = $address->getAddress();
            }
        });

        DB::transaction($dispatch);

        $this->assertSame(0, $recipient->notifications()->count());
        $this->assertDatabaseCount('notifications', $other ? 1 : 0);
        $this->assertSame($other ? [[$other->id, 'database'], [$other->id, 'mail']] : [], $attempts);
        $this->assertSame($other ? [$other->email] : [], $addresses);
        $this->assertCount($other ? 1 : 0, $this->outbox->messages());
        Queue::assertNothingPushed();
        if ($other !== null) {
            $this->assertSame($otherType, $other->unreadNotifications()->sole()->data['notification_type']);
            $mail = $this->outbox->messages()->sole()->getOriginalMessage();
            $this->assertSame($other->email, $mail->getTo()[0]->getAddress());
        }
    }

    /** @return array{User, Closure} */
    private function scenario(string $case, ?User $other = null): array
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();

        if (str_starts_with($case, 'chat')) {
            $toCoach = $case === 'chat coach';
            $message = $this->chat($student, $coach, $toCoach ? $student : $coach);
            if ($other !== null) {
                $room = $message->chatRoom;
                $this->assign($room->enrollment->certification, $other);
                $this->joinRoom($room, $other);
            }

            return [$toCoach ? $coach : $student, fn () => $this->service->chatMessageSent($message->fresh())];
        }

        if (in_array($case, ['question', 'reply'], true)) {
            $thread = QaThread::factory()->for($student)->create();
            $this->assign($thread->certification, $coach);
            if ($case === 'question') {
                if ($other !== null) {
                    $this->assign($thread->certification, $other);
                }

                return [$coach, fn () => $this->service->qaThreadPosted($thread->fresh())];
            }
            $reply = $this->reply($thread, $coach);

            return [$student, fn () => $this->service->qaReplyPosted($reply->fresh())];
        }

        if ($case === 'reservation') {
            $meeting = $this->meeting($student, $coach);

            return [$coach, fn () => $this->service->meetingReserved($meeting->fresh())];
        }

        $toCoach = $case === 'cancel coach';
        $meeting = $this->meeting($student, $coach, $toCoach ? $student : $coach);

        return [$toCoach ? $coach : $student, fn () => $this->service->meetingCanceled($meeting->fresh())];
    }
}
