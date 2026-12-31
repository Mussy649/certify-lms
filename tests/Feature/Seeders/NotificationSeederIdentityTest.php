<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\QaReplyReceivedNotification;
use Database\Seeders\NotificationDemoDataSeeder;
use Database\Seeders\NotificationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Ramsey\Uuid\Uuid;

class NotificationSeederIdentityTest extends NotificationSeederTestCase
{
    public function test_immediate_manual_messages_seconds_apart_are_not_seed_candidates(): void
    {
        $this->freezeTime();
        $this->seedBusinessData();
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $room = ChatRoom::forUser($student)->forUser($coach)->firstOrFail();
        foreach (['初回の手動投稿', '続けて送った別の投稿'] as $body) {
            $message = ChatMessage::factory()->create([
                'chat_room_id' => $room->id,
                'sender_user_id' => $coach->id,
                'body' => $body,
            ]);
            Notification::sendNow($student, new ChatMessageReceivedNotification($message), ['database']);
            $this->travel(20)->seconds();
        }

        $before = $this->snapshot('notifications');
        $this->assertCount(2, $before);
        $this->seedNotifications();
        $this->assertSame($before, array_intersect_key($this->snapshot('notifications'), $before));
        $seeded = $student->notifications()->whereNotIn('id', array_keys($before))->get()
            ->where('data.notification_type', 'chat_message_received');
        $this->assertCount(16, $seeded);
        foreach ($seeded as $row) {
            $this->assertTrue($row->created_at->lt($room->created_at));
        }
    }

    public function test_distinct_reply_with_same_excerpt_does_not_hide_the_seed_event(): void
    {
        $this->seedBusinessData();
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $thread = QaThread::visibleTo($coach)->where('user_id', $student->id)
            ->whereHas('replies', fn ($query) => $query->where('user_id', $coach->id))
            ->latest()->firstOrFail();
        $seed = $thread->replies()->where('user_id', $coach->id)->firstOrFail();
        $prefix = str_repeat('回答の共通部分', 30);
        $seed->update(['body' => $prefix.'元の回答']);
        $manual = QaReply::factory()->for($thread, 'thread')->for($coach)->create(['body' => $prefix.'別の回答']);
        Notification::sendNow($student, new QaReplyReceivedNotification($manual), ['database']);
        $original = $student->notifications()->sole();
        $this->assertSame($original->data, (new QaReplyReceivedNotification($seed))->toArray($student));

        $this->seedNotifications();
        $this->assertSame($original->getAttributes(), $original->fresh()->getAttributes());
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, "certify-lms:notification:{$student->id}:qa_reply_received:{$seed->id}");
        $this->assertTrue($student->notifications()->whereKey($id->toString())->exists());
    }

    public function test_removing_a_seed_question_does_not_increase_the_coach_inbox_on_rerun(): void
    {
        $this->seedBusinessData();
        $this->seedNotifications();
        $coach = $this->recipient('coach');
        $before = $coach->notifications()->get();
        $this->assertCount(30, $before);
        $row = $before->firstWhere('data.notification_type', 'qa_thread_posted');
        $thread = QaThread::findOrFail($row->data['resource_id']);
        $thread->delete();
        $this->assertModelMissing($thread);

        $this->seedNotifications();
        $after = $coach->notifications()->get();
        $this->assertCount(30, $after);
        $this->assertEqualsCanonicalizing($before->modelKeys(), $after->modelKeys());
    }

    public function test_failed_coach_insert_rolls_back_both_inboxes_and_allows_retry(): void
    {
        $this->seedBusinessData();
        $this->seed(NotificationDemoDataSeeder::class);
        $messages = $this->snapshot('chat_messages');
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $level = DB::transactionLevel();
        $attempts = 0;
        DatabaseNotification::creating(function (DatabaseNotification $row) use ($student, $coach, $level, &$attempts): void {
            if ($row->notifiable_id !== $coach->id || ++$attempts !== 2) {
                return;
            }

            $this->assertGreaterThan($level, DB::transactionLevel());
            $this->assertSame(26, $student->notifications()->count());
            $this->assertSame(1, $coach->notifications()->count());
            // コーチの2件目だけ存在しない列を含め、実際のINSERTを失敗させる。
            $row->setAttribute('invalid_seed_column', 1);
        });

        try {
            $this->seed(NotificationSeeder::class);
            $this->fail('通知の保存エラーが伝播していません。');
        } catch (QueryException $exception) {
            $this->assertSame('42S22', $exception->getCode());
            $this->assertStringContainsString('invalid_seed_column', $exception->getSql());
        }

        $this->assertSame(2, $attempts);
        $this->assertSame($level, DB::transactionLevel());
        $this->assertDatabaseCount('notifications', 0);
        $this->assertNoDispatch();

        $this->seedNotifications();
        $this->assertSame($messages, $this->snapshot('chat_messages'));
        $this->assertSame(26, $student->notifications()->count());
        $this->assertSame(30, $coach->notifications()->count());
        $this->assertSame(21, $student->unreadNotifications()->count());
        $this->assertSame(24, $coach->unreadNotifications()->count());
    }
}
