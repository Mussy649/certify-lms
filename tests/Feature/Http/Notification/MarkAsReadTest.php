<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\CertificationStatus;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarkAsReadTest extends TestCase
{
    use CreatesNotifications, RefreshDatabase;

    private const UNAVAILABLE = '対象が削除されたか、閲覧権限がないため表示できません。';

    public function test_reading_chat_twice_preserves_first_read_time_and_other_unread_rows(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $room = $this->roomFor($user);
        $item = $this->notification($user, 'chat_message_received', $room->id);
        $other = $this->notification($user);
        $url = route('notifications.markAsRead', $item);
        $first = now();

        $this->actingAs($user)->post($url)->assertRedirect(route('chat.show', $room));
        $this->assertEquals($first, $item->fresh()->read_at);
        $this->travel(5)->minutes();
        $this->post($url)->assertRedirect(route('chat.show', $room));
        $this->assertEquals($first, $item->fresh()->read_at);
        $this->assertNull($other->fresh()->read_at);
        $this->get(route('notifications.index'))->assertOk()
            ->assertViewHas('unreadCount', 1)->assertSee('通知 (1 件未読)');
    }

    public function test_assigned_coach_can_open_new_question(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->create();
        $this->assign($thread->certification, $coach);
        $item = $this->notification($coach, 'qa_thread_posted', $thread->id);

        $this->assertDestination($coach, $item, route('qa-board.show', $thread));
    }

    public function test_reply_links_to_its_question(): void
    {
        $thread = QaThread::factory()->create();
        $item = $this->notification($thread->user, 'qa_reply_received', $thread->id);

        $this->assertDestination($thread->user, $item, route('qa-board.show', $thread));
    }

    public function test_reserved_meeting_opens_for_its_coach(): void
    {
        $meeting = Meeting::factory()->reserved()->create();
        $item = $this->notification($meeting->coach, 'meeting_reserved', $meeting->id);

        $this->assertDestination($meeting->coach, $item, route('meetings.show', $meeting));
    }

    public function test_detached_coach_can_still_open_their_reserved_meeting(): void
    {
        $enrollment = Enrollment::factory()->create();
        $coach = User::factory()->coach()->create();
        $certification = $enrollment->certification;
        $this->assign($certification, $coach);
        $meeting = Meeting::factory()->reserved()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $enrollment->user_id,
            'coach_id' => $coach->id,
        ]);
        $item = $this->notification($coach, 'meeting_reserved', $meeting->id);
        $this->assertSame(1, $certification->coaches()->detach($coach->id));

        $url = route('meetings.show', $meeting);
        $this->assertDestination($coach, $item, $url);
        $this->get($url)->assertOk()->assertViewHas('meeting', fn ($shown) => $shown->is($meeting));
    }

    public function test_graduate_can_open_own_canceled_meeting(): void
    {
        $user = User::factory()->graduated()->create();
        $meeting = Meeting::factory()->canceled()->create([
            'student_id' => $user->id,
            'enrollment_id' => Enrollment::factory()->for($user),
        ]);
        $item = $this->notification($user, 'meeting_canceled', $meeting->id);

        $this->assertDestination($user, $item, route('meetings.show', $meeting));
    }

    public function test_graduate_cannot_open_another_students_meeting(): void
    {
        $user = User::factory()->graduated()->create();
        $this->assertUnavailable($user, $this->notification($user, 'meeting_reserved', Meeting::factory()->create()->id));
    }

    public function test_deleted_question_is_unavailable(): void
    {
        $thread = QaThread::factory()->create();
        $user = $thread->user;
        $item = $this->notification($user, 'qa_reply_received', $thread->id);
        $thread->delete();

        $this->assertUnavailable($user, $item);
    }

    public function test_archived_certification_blocks_its_question(): void
    {
        $thread = QaThread::factory()->create();
        $item = $this->notification($thread->user, 'qa_reply_received', $thread->id);
        $thread->certification->update(['status' => CertificationStatus::Archived, 'archived_at' => now()]);

        $this->assertUnavailable($thread->user, $item);
    }

    public function test_detached_coach_cannot_open_chat_despite_remaining_membership(): void
    {
        $coach = User::factory()->coach()->create();
        $room = $this->roomFor(User::factory()->create());
        $certification = $room->enrollment->certification;
        $this->assign($certification, $coach);
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $coach->id]);
        $item = $this->notification($coach, 'chat_message_received', $room->id);
        $certification->coaches()->detach($coach->id);

        $this->assertUnavailable($coach, $item);
    }

    public function test_detached_coach_cannot_open_question(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->create();
        $this->assign($thread->certification, $coach);
        $item = $this->notification($coach, 'qa_thread_posted', $thread->id);
        $thread->certification->coaches()->detach($coach->id);

        $this->assertUnavailable($coach, $item);
    }

    public function test_graduate_cannot_open_chat_even_as_a_member(): void
    {
        $user = User::factory()->graduated()->create();
        $this->assertUnavailable($user, $this->notification($user, 'chat_message_received', $this->roomFor($user)->id));
    }

    public function test_graduate_cannot_open_own_question(): void
    {
        $user = User::factory()->graduated()->create();
        $thread = QaThread::factory()->for($user)->create();
        $this->assertUnavailable($user, $this->notification($user, 'qa_reply_received', $thread->id));
    }

    public static function invalidTargets(): array
    {
        return [['unknown', null], ['qa_reply_received', 'https://example.invalid/'], ['meeting_reserved', '//example.invalid']];
    }

    #[DataProvider('invalidTargets')]
    public function test_invalid_target_never_redirects_externally(string $type, ?string $id): void
    {
        $thread = QaThread::factory()->create();
        $item = $this->notification($thread->user, $type, $id ?? $thread->id);
        $item->update(['data' => $item->data + ['url' => 'https://example.invalid/']]);

        $this->assertUnavailable($thread->user, $item);
    }

    private function assertDestination(User $user, DatabaseNotification $item, string $url): void
    {
        $this->actingAs($user)->post(route('notifications.markAsRead', $item))->assertRedirect($url);
        $this->assertNotNull($item->fresh()->read_at);
    }

    private function assertUnavailable(User $user, DatabaseNotification $item): void
    {
        $this->assertDestination($user, $item, route('notifications.index'));
        $this->get(route('notifications.index'))->assertOk()->assertSeeText(self::UNAVAILABLE);
    }

    private function roomFor(User $student): ChatRoom
    {
        $room = ChatRoom::factory()->for(Enrollment::factory()->for($student))->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);

        return $room;
    }

    private function assign(Certification $certification, User $coach): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
