<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Enums\MeetingStatus;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\Notifications\QaThreadPostedNotification;
use App\Services\NotificationLinkResolver;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\NotificationDemoDataSeeder;
use Database\Seeders\NotificationSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class NotificationSeederTest extends NotificationSeederTestCase
{
    public function test_database_seeder_populates_only_the_two_fixed_inboxes_in_order(): void
    {
        $order = [];
        foreach ([NotificationDemoDataSeeder::class, NotificationSeeder::class] as $seeder) {
            $this->app->resolving($seeder, function ($instance) use (&$order): void {
                $order[] = $instance::class;
            });
        }

        // 全体の初期投入は一度だけ。再実行の保証は通知用の二つに限定する。
        $this->seed(DatabaseSeeder::class);
        $this->assertSame([NotificationDemoDataSeeder::class, NotificationSeeder::class], $order);
        $this->assertNoDispatch();
        $this->assertDatabaseCount('notifications', 56);
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $this->assertInbox($student, 21, 5);
        $this->assertInbox($coach, 24, 6);

        $counts = $student->notifications()->get()->countBy(fn ($row) => $row->data['notification_type']);
        $this->assertSame(16, $counts->get('chat_message_received'));
        $this->assertSame(10, $counts->get('qa_reply_received'));
        $this->assertEqualsCanonicalizing(
            ['chat_message_received', 'qa_thread_posted', 'meeting_reserved', 'meeting_canceled'],
            $coach->notifications()->get()->pluck('data.notification_type')->unique()->all(),
        );
    }

    private function assertInbox(User $user, int $unread, int $read): void
    {
        $this->assertSame($unread + $read, $user->notifications()->count());
        $this->assertSame($unread, $user->unreadNotifications()->count());
        $this->assertSame($read, $user->readNotifications()->count());
        foreach ($user->notifications()->get() as $row) {
            $this->assertTrue(Str::isUuid($row->id));
            $this->assertTrue(Str::isUlid($row->notifiable_id));
            $this->assertTrue(Str::isUlid($row->data['resource_id']));
            $this->assertTrue($row->created_at->lte(now()));
            if ($row->read_at !== null) {
                $this->assertTrue($row->read_at->between($row->created_at, now()));
            }
        }
    }

    public function test_every_notification_matches_a_distinct_event_and_an_accessible_destination(): void
    {
        $this->seedBusinessData();
        $this->seedNotifications();
        $this->assertDatabaseCount('notifications', 56);
        $seen = [];
        $opened = [];
        foreach ([$this->recipient('student'), $this->recipient('coach')] as $user) {
            $this->actingAs($user);
            foreach ($user->notifications()->get() as $row) {
                [$event, $actor, $route, $class] = $this->source($row);
                $type = $row->data['notification_type'];
                $key = "{$user->id}:{$type}:{$event->id}";
                $this->assertArrayNotHasKey($key, $seen);
                $seen[$key] = true;
                $this->assertNotNull($actor);
                $this->assertNotSame($user->id, $actor);
                $this->assertTrue(Str::isUlid($event->id));
                $this->assertSame($this->eventUuid($row, $event->id), $row->id);
                $this->assertSame($class, $row->type);
                $expected = (new $class($event))->toArray($user);
                $this->assertSame($expected, $row->data);
                $url = route($route, $expected['resource_id']);
                $this->assertSame($url, app(NotificationLinkResolver::class)->resolve($user, $row));

                // 全件の閲覧可否を確認し、HTTP 操作は受信者・種別ごとに代表一件に絞る。
                if (! isset($opened[$user->id][$type])) {
                    $this->post(route('notifications.markAsRead', $row->id))->assertRedirect($url);
                    $this->assertNotNull($row->fresh()->read_at);
                    $this->get($url)->assertOk();
                    $opened[$user->id][$type] = true;
                }
            }
        }
        $this->assertCount(56, $seen);
    }

    private function source(DatabaseNotification $row): array
    {
        $id = $row->data['resource_id'];
        // 同じルームや質問に同時刻の投稿があっても、元のメッセージ・回答の ID まで照合する。
        $matches = fn ($model) => $this->eventUuid($row, $model->id) === $row->id;
        switch ($row->data['notification_type']) {
            case 'chat_message_received':
                $message = ChatMessage::where('chat_room_id', $id)->get()->sole($matches);
                $this->assertTrue($message->created_at->equalTo($row->created_at));

                return [$message, $message->sender_user_id, 'chat.show', ChatMessageReceivedNotification::class];
            case 'qa_reply_received':
                $reply = QaReply::where('qa_thread_id', $id)->get()->sole($matches);
                $this->assertSame($row->notifiable_id, $reply->thread->user_id);
                $this->assertTrue($reply->created_at->equalTo($row->created_at));

                return [$reply, $reply->user_id, 'qa-board.show', QaReplyReceivedNotification::class];
            case 'qa_thread_posted':
                $thread = QaThread::findOrFail($id);

                return [$thread, $thread->user_id, 'qa-board.show', QaThreadPostedNotification::class];
            case 'meeting_reserved':
                $meeting = Meeting::findOrFail($id);
                $this->assertSame($row->notifiable_id, $meeting->coach_id);

                return [$meeting, $meeting->student_id, 'meetings.show', MeetingReservedNotification::class];
            case 'meeting_canceled':
                $meeting = Meeting::findOrFail($id);
                $this->assertSame(MeetingStatus::Canceled, $meeting->status);
                $this->assertSame($meeting->student_id, $meeting->canceled_by_user_id);

                return [$meeting, $meeting->canceled_by_user_id, 'meetings.show', MeetingCanceledNotification::class];
            default:
                $this->fail('想定外の通知種別です。');
        }
    }

    private function eventUuid(DatabaseNotification $row, string $source): string
    {
        $type = $row->data['notification_type'];

        return Uuid::uuid5(Uuid::NAMESPACE_URL, "certify-lms:notification:{$row->notifiable_id}:{$type}:{$source}")->toString();
    }
}
