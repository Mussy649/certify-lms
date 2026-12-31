<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\User;
use App\Services\ChatUnreadCountService;
use App\Services\MeetingQuotaService;
use Database\Seeders\NotificationDemoDataSeeder;
use Database\Seeders\NotificationSeeder;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

class NotificationSeederEffectsTest extends NotificationSeederTestCase
{
    public function test_only_demo_messages_and_their_rooms_change_before_notifications_are_inserted(): void
    {
        $this->seedBusinessData();
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $quota = app(MeetingQuotaService::class);
        $remaining = $quota->remaining($student);
        $tables = ['meetings', 'meeting_memos', 'meeting_quota_transactions', 'qa_threads', 'qa_replies', 'chat_members'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $this->snapshot($table);
        }
        $limits = User::orderBy('id')->pluck('max_meetings', 'id')->all();
        $rooms = $this->snapshot('chat_rooms');
        $messages = $this->snapshot('chat_messages');
        $unread = app(ChatUnreadCountService::class);
        $initial = $unread->messageCountsByRoomForUser(ChatRoom::forUser($student)->get(), $student);

        $this->travel(1)->hour();
        $this->seed(NotificationDemoDataSeeder::class);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertNoDispatch();
        $after = $this->snapshot('chat_messages');
        $this->assertSame($messages, array_intersect_key($after, $messages));
        $added = collect(array_diff_key($after, $messages));
        $this->assertCount(12, $added);
        $this->assertCount(12, $added->pluck('body')->unique());
        $this->assertSame($rooms, $this->snapshot('chat_rooms'));

        $current = $unread->messageCountsByRoomForUser(ChatRoom::forUser($student)->get(), $student);
        $this->assertSame(array_sum($initial) + 12, array_sum($current));
        foreach ($added->groupBy('chat_room_id') as $roomId => $rows) {
            $room = ChatRoom::findOrFail($roomId);
            $this->assertSame($student->id, $room->enrollment->user_id);
            $this->assertTrue($room->enrollment->certification->coaches()->whereKey($coach->id)->exists());
            $this->assertTrue($room->members()->where('user_id', $coach->id)->exists());
            $this->assertSame($initial[$roomId] + $rows->count(), $current[$roomId]);
            $this->assertSame($room->messages()->max('created_at'), $room->getRawOriginal('last_message_at'));
            $oldest = collect($messages)->where('chat_room_id', $roomId)->min('created_at');
            $this->assertNotNull($oldest);
            foreach ($rows as $row) {
                $this->assertTrue(Str::isUlid($row['id']));
                $this->assertSame($coach->id, $row['sender_user_id']);
                $this->assertLessThan($oldest, $row['created_at']);
                $timestamp = (new Ulid($row['id']))->getDateTime()->getTimestamp();
                $this->assertSame($timestamp, strtotime($row['created_at']));
                $this->assertLessThanOrEqual(now()->toDateTimeString(), $row['created_at']);
            }
        }

        $afterRooms = $this->snapshot('chat_rooms');
        $this->seed(NotificationSeeder::class);
        $this->assertNoDispatch();
        $this->assertDatabaseCount('notifications', 56);
        $this->assertSame($after, $this->snapshot('chat_messages'));
        $this->assertSame($afterRooms, $this->snapshot('chat_rooms'));
        $this->assertSame($limits, User::orderBy('id')->pluck('max_meetings', 'id')->all());
        $this->assertSame($remaining, $quota->remaining($student->fresh()));
        foreach ($tables as $table) {
            $this->assertTrue($before[$table] === $this->snapshot($table), "{$table} に変更があります。");
        }
    }

    public function test_chat_list_preview_and_timestamp_refer_to_the_latest_post_after_demo_import(): void
    {
        $this->seedBusinessData();
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $room = ChatRoom::forUser($student)->forUser($coach)->firstOrFail();
        $this->travel(30)->minutes();
        $manual = ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $student->id,
            'body' => '既存ルームへの手動投稿',
        ]);
        $before = $room->fresh()->getAttributes();
        $this->travel(1)->hour();
        $this->seed(NotificationDemoDataSeeder::class);
        $this->assertNoDispatch();
        $this->assertModelExists($manual);

        // 一覧のプレビューは latestMessage、時刻は last_message_at を参照する。
        $listed = ChatRoom::forUser($student)->with('latestMessage')->orderByLastMessage()->get();
        $this->assertTrue($listed->first()->last_message_at->equalTo($listed->max('last_message_at')));
        $updated = $listed->find($room->id);
        $latest = $updated->messages()->latest()->firstOrFail();
        $this->assertSame($before, $updated->getAttributes());
        $this->assertSame($manual->id, $latest->id);
        $this->assertSame($manual->body, $updated->latestMessage?->body);
        $this->assertTrue($updated->last_message_at->equalTo($manual->created_at));
        $this->assertTrue($updated->last_message_at->equalTo($latest->created_at));
        $this->assertSame($latest->id, $updated->latestMessage?->id);
    }
}
