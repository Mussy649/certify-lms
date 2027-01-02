<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Enrollment;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotification;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\Notifications\QaThreadPostedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;

class DispatchRecipientsTest extends DispatchTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_student_reaches_only_current_coaches_who_participate_once_each(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $message = $this->chat($student, $coach, $student);
        $room = $message->chatRoom;
        $certification = $room->enrollment->certification;
        $former = User::factory()->coach()->create();
        $this->assign($certification, $former, former: true);
        $this->joinRoom($room, $former);
        $this->joinRoom($room, User::factory()->coach()->create());
        $this->assign($certification, User::factory()->coach()->create());
        $second = User::factory()->coach()->create();
        $this->assign($certification, $second);
        $this->joinRoom($room, $second);
        $inactive = User::factory()->coach()->withdrawn()->create();
        $this->assign($certification, $inactive);
        $this->joinRoom($room, $inactive);

        DB::transaction(fn () => $this->service->chatMessageSent($message->fresh()));

        $this->assertOnlyRecipients(ChatMessageReceivedNotification::class, $coach, $second);
    }

    public function test_coach_reaches_student_and_other_participating_coach_without_duplicates(): void
    {
        $student = User::factory()->student()->create();
        $sender = User::factory()->coach()->create();
        $other = User::factory()->coach()->create();
        $message = $this->chat($student, $sender, $sender);
        $room = $message->chatRoom;
        $this->assign($room->enrollment->certification, $other);
        $this->joinRoom($room, $other);

        DB::transaction(fn () => $this->service->chatMessageSent($message->fresh()));

        $this->assertOnlyRecipients(ChatMessageReceivedNotification::class, $student, $other);
    }

    public function test_deleted_enrollment_has_no_recipients(): void
    {
        $student = User::factory()->student()->create();
        $message = $this->chat($student, User::factory()->coach()->create(), $student);
        $message->chatRoom->enrollment->delete();

        DB::transaction(fn () => $this->service->chatMessageSent($message->fresh()));

        Notification::assertNothingSent();
    }

    public function test_new_question_reaches_only_current_assigned_coaches(): void
    {
        $thread = QaThread::factory()->create();
        $first = User::factory()->coach()->create();
        $second = User::factory()->coach()->create();
        $this->assign($thread->certification, $first);
        $this->assign($thread->certification, $second);
        $this->assign($thread->certification, User::factory()->coach()->graduated()->create());
        $this->assign($thread->certification, User::factory()->coach()->create(), former: true);
        User::factory()->coach()->create();
        Enrollment::factory()->for($thread->certification)->create();

        DB::transaction(fn () => $this->service->qaThreadPosted($thread->fresh()));

        $this->assertOnlyRecipients(QaThreadPostedNotification::class, $first, $second);
    }

    public static function authors(): array
    {
        return [['coach'], ['student']];
    }

    #[DataProvider('authors')]
    public function test_reply_reaches_only_question_owner_and_not_past_repliers(string $role): void
    {
        $thread = QaThread::factory()->create();
        $author = User::factory()->{$role}()->create();
        if ($role === 'coach') {
            $this->assign($thread->certification, $author);
        }
        $this->reply($thread, User::factory()->student()->create());
        $reply = $this->reply($thread, $author);

        DB::transaction(fn () => $this->service->qaReplyPosted($reply));

        $this->assertOnlyRecipients(QaReplyReceivedNotification::class, $thread->user);
    }

    public function test_self_reply_sends_nothing(): void
    {
        $thread = QaThread::factory()->create();
        $reply = $this->reply($thread, $thread->user);

        DB::transaction(fn () => $this->service->qaReplyPosted($reply));

        Notification::assertNothingSent();
    }

    public function test_reservation_reaches_only_booked_coach(): void
    {
        $coach = User::factory()->coach()->create();
        $meeting = $this->meeting(User::factory()->student()->create(), $coach);
        $this->assign($meeting->enrollment->certification, User::factory()->coach()->create());

        DB::transaction(fn () => $this->service->meetingReserved($meeting->fresh()));

        $this->assertOnlyRecipients(MeetingReservedNotification::class, $coach);
    }

    #[DataProvider('authors')]
    public function test_cancellation_reaches_only_opposite_party_even_after_detachment(string $role): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $meeting = $this->meeting($student, $coach, $role === 'coach' ? $coach : $student);
        $certification = $meeting->enrollment->certification;
        $this->assertSame(1, $certification->coaches()->detach($coach->id));
        $this->assign($certification, User::factory()->coach()->create());

        DB::transaction(fn () => $this->service->meetingCanceled($meeting->fresh()));

        $this->assertOnlyRecipients(MeetingCanceledNotification::class, $role === 'coach' ? $student : $coach);
    }

    private function assertOnlyRecipients(string $class, User ...$recipients): void
    {
        // 全配信数と各受信者のチャネル別件数で、対象外への配信と重複を同時に検出する。
        Notification::assertCount(count($recipients) * 2);
        foreach ($recipients as $recipient) {
            foreach (['database', 'mail'] as $channel) {
                $sent = Notification::sent(
                    $recipient,
                    $class,
                    fn (BusinessNotification $notice, array $channels) => $channels === [$channel],
                );
                $this->assertCount(1, $sent, "$class / $channel");
            }
        }
    }
}
