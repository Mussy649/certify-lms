<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\MeetingMemo;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\BusinessNotification;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\Notifications\QaThreadPostedNotification;
use App\Services\NotificationLinkResolver;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;

class BusinessNotificationTest extends DispatchTestCase
{
    public function test_chat_never_exposes_message_body(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $message = $this->chat($student, $coach, $student, 'CHAT_PRIVATE_731 本文は非公開');

        [$inbox, $mail] = $this->deliver(
            fn () => $this->service->chatMessageSent($message),
            $coach, ChatMessageReceivedNotification::class, 'chat_message_received',
            $message->chat_room_id, 'chat.show',
        );

        $this->assertStringNotContainsString('CHAT_PRIVATE_731', $inbox);
        $this->assertStringNotContainsString('CHAT_PRIVATE_731', $mail);
    }

    public function test_new_question_uses_an_excerpt_of_the_title(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->create([
            'title' => '学習順序の相談'.str_repeat('資格試験', 42).'TITLE_END',
            'body' => 'QUESTION_PRIVATE_731',
        ]);
        $this->assign($thread->certification, $coach);

        [$inbox, $mail] = $this->deliver(
            fn () => $this->service->qaThreadPosted($thread),
            $coach, QaThreadPostedNotification::class, 'qa_thread_posted',
            $thread->id, 'qa-board.show',
        );

        $this->assertStringContainsString('学習順序の相談', $inbox);
        $this->assertStringContainsString('学習順序の相談', $mail);
        $this->assertStringNotContainsString('TITLE_END', $inbox.$mail);
        $this->assertStringNotContainsString('QUESTION_PRIVATE_731', $inbox.$mail);
    }

    public function test_reply_preview_is_only_in_the_inbox_and_links_to_the_thread(): void
    {
        $thread = QaThread::factory()->create();
        $coach = User::factory()->coach()->create();
        $this->assign($thread->certification, $coach);
        $reply = $this->reply($thread, $coach, 'REPLY_731'.str_repeat('回答本文', 100).'REPLY_END');

        [$inbox, $mail] = $this->deliver(
            fn () => $this->service->qaReplyPosted($reply),
            $thread->user, QaReplyReceivedNotification::class, 'qa_reply_received',
            $thread->id, 'qa-board.show',
        );

        $this->assertStringContainsString('REPLY_731', $inbox);
        $this->assertStringNotContainsString('REPLY_END', $inbox);
        $this->assertStringNotContainsString('REPLY_731', $mail);
        $this->assertStringNotContainsString('回答本文', $mail);
        $this->assertStringNotContainsString('REPLY_END', $mail);
    }

    public static function meetingEvents(): array
    {
        return [
            ['meetingReserved', MeetingReservedNotification::class, 'meeting_reserved'],
            ['meetingCanceled', MeetingCanceledNotification::class, 'meeting_canceled'],
        ];
    }

    #[DataProvider('meetingEvents')]
    public function test_meeting_details_stay_private(string $method, string $class, string $type): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $meeting = $this->meeting($student, $coach, $method === 'meetingCanceled' ? $student : null);
        $meeting->update(['topic' => 'TOPIC_PRIVATE_731']);
        MeetingMemo::factory()->forMeeting($meeting)->create(['body' => 'MEMO_PRIVATE_731']);

        [$inbox, $mail] = $this->deliver(
            fn () => $this->service->{$method}($meeting),
            $coach, $class, $type, $meeting->id, 'meetings.show',
        );

        foreach (['TOPIC_PRIVATE_731', 'MEMO_PRIVATE_731'] as $private) {
            $this->assertStringNotContainsString($private, $inbox);
            $this->assertStringNotContainsString($private, $mail);
        }
    }

    /** @return array{string, string} 保存データとメモリ内で生成したメールの件名・本文 */
    private function deliver(
        Closure $dispatch,
        User $recipient,
        string $class,
        string $type,
        string $resourceId,
        string $route,
    ): array {
        $events = [];
        Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$events): void {
            $events[] = $event;
        });

        DB::transaction(function () use ($dispatch, $recipient): void {
            $dispatch();
            $this->assertSame(1, $recipient->unreadNotifications()->count());
            $this->assertCount(0, $this->outbox->messages());
        });

        Queue::assertNothingPushed();
        $this->assertSame(['database', 'mail'], array_column($events, 'channel'));
        foreach ($events as $event) {
            $this->assertTrue($recipient->is($event->notifiable));
            $this->assertInstanceOf(BusinessNotification::class, $event->notification);
            $this->assertInstanceOf($class, $event->notification);
            $this->assertNotInstanceOf(ShouldQueue::class, $event->notification);
            $this->assertEqualsCanonicalizing(['database', 'mail'], $event->notification->via($recipient));
        }

        $this->assertDatabaseCount('notifications', 1);
        $row = $recipient->notifications()->sole();
        $this->assertNull($row->read_at);
        $data = $row->data;
        $this->assertEqualsCanonicalizing(['notification_type', 'title', 'message', 'resource_id'], array_keys($data));
        $this->assertSame($type, $data['notification_type']);
        $this->assertSame($resourceId, $data['resource_id']);
        foreach (['title', 'message'] as $key) {
            $this->assertIsString($data[$key]);
            $this->assertNotSame('', trim($data[$key]));
        }

        $url = route($route, $resourceId);
        $this->assertSame($url, app(NotificationLinkResolver::class)->resolve($recipient, $row));
        $email = $this->outbox->messages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame([$recipient->email], array_map(fn ($to) => $to->getAddress(), $email->getTo()));
        $this->assertSame([], $email->getCc());
        $this->assertSame([], $email->getBcc());
        $html = html_entity_decode((string) $email->getHtmlBody());
        $this->assertStringContainsString('href="'.$url.'"', $html);

        return [implode("\n", $data), $email->getSubject()."\n".$html."\n".$email->getTextBody()];
    }
}
