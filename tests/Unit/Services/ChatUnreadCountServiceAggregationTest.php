<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\UserRole;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\ChatUnreadCountService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChatUnreadCountServiceAggregationTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $coach;

    private CarbonImmutable $readAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->readAt = CarbonImmutable::parse('2026-06-01 12:00:00');
        $this->travelTo($this->readAt->addMinute());
        $this->student = User::factory()->student()->inProgress()->create();
        $this->coach = User::factory()->coach()->inProgress()->create();
    }

    public static function readers(): array
    {
        return [
            'student' => [UserRole::Student],
            'coach' => [UserRole::Coach],
        ];
    }

    #[DataProvider('readers')]
    public function test_only_other_messages_after_last_read_are_unread(UserRole $role): void
    {
        [$reader, $other] = $this->participants($role);
        $room = $this->createRoom($reader, $this->readAt);
        $this->createMessage($room, $other, $this->readAt->addSecond());
        $this->createMessage($room, $reader, $this->readAt->addSeconds(2));
        $this->createMessage($room, $other, $this->readAt->addSeconds(3));

        $this->assertUnreadCounts($reader, [$room], [$room->id => 2]);
    }

    #[DataProvider('readers')]
    public function test_message_at_last_read_is_already_read(UserRole $role): void
    {
        [$reader, $other] = $this->participants($role);
        $room = $this->createRoom($reader, $this->readAt);
        $this->createMessage($room, $other, $this->readAt);

        $this->assertUnreadCounts($reader, [$room], [$room->id => 0]);
    }

    #[DataProvider('readers')]
    public function test_message_before_last_read_is_already_read(UserRole $role): void
    {
        [$reader, $other] = $this->participants($role);
        $room = $this->createRoom($reader, $this->readAt);
        $this->createMessage($room, $other, $this->readAt->subSecond());

        $this->assertUnreadCounts($reader, [$room], [$room->id => 0]);
    }

    #[DataProvider('readers')]
    public function test_own_message_is_not_unread_when_last_read_is_null(UserRole $role): void
    {
        [$reader] = $this->participants($role);
        $room = $this->createRoom($reader, null);
        $this->createMessage($room, $reader, $this->readAt);

        $this->assertUnreadCounts($reader, [$room], [$room->id => 0]);
    }

    #[DataProvider('readers')]
    public function test_only_room_with_other_unread_messages_counts_toward_badge(UserRole $role): void
    {
        [$reader, $other] = $this->participants($role);
        $ownRoom = $this->createRoom($reader, $this->readAt);
        $this->createMessage($ownRoom, $reader, $this->readAt->addSecond());

        $otherRoom = $this->createRoom($reader, null);
        $this->createMessage($otherRoom, $other, $this->readAt->subSecond());
        $this->createMessage($otherRoom, $other, $this->readAt->addSecond());

        $this->assertUnreadCounts($reader, [$ownRoom, $otherRoom], [$ownRoom->id => 0, $otherRoom->id => 2]);
    }

    public function test_coach_counts_messages_from_another_coach_but_not_their_own(): void
    {
        $room = $this->createRoom($this->coach, $this->readAt);
        $otherCoach = User::factory()->coach()->inProgress()->create();
        ChatMember::factory()->create([
            'chat_room_id' => $room->id,
            'user_id' => $otherCoach->id,
            'joined_at' => $this->readAt->subHour(),
            'last_read_at' => now(),
        ]);

        $this->createMessage($room, $this->coach, $this->readAt->addSecond());
        $this->assertUnreadCounts($this->coach, [$room], [$room->id => 0]);

        $this->createMessage($room, $otherCoach, $this->readAt->addSeconds(2));
        $this->assertUnreadCounts($this->coach, [$room], [$room->id => 1]);
    }

    public function test_room_count_excludes_an_unread_room_for_a_non_member(): void
    {
        $room = $this->createRoom($this->coach, $this->readAt);
        $this->createMessage($room, $this->student, $this->readAt->addSecond());
        $nonMember = User::factory()->coach()->inProgress()->create();

        $service = app(ChatUnreadCountService::class);
        $this->assertSame(1, $service->roomCountForUser($this->coach));
        $this->assertSame(0, $service->roomCountForUser($nonMember));
    }

    /** @return array{User, User} */
    private function participants(UserRole $role): array
    {
        return $role === UserRole::Student ? [$this->student, $this->coach] : [$this->coach, $this->student];
    }

    private function createRoom(User $reader, ?CarbonImmutable $lastReadAt): ChatRoom
    {
        $enrollment = Enrollment::factory()->for($this->student)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        foreach ([$this->student, $this->coach] as $member) {
            ChatMember::factory()->create([
                'chat_room_id' => $room->id,
                'user_id' => $member->id,
                'joined_at' => $this->readAt->subHour(),
                'last_read_at' => $member->is($reader) ? $lastReadAt : now(),
            ]);
        }

        return $room;
    }

    private function createMessage(ChatRoom $room, User $sender, CarbonImmutable $createdAt): void
    {
        ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $sender->id,
            'created_at' => $createdAt,
        ]);
    }

    /**
     * @param list<ChatRoom> $rooms
     * @param array<string, int> $expected
     */
    private function assertUnreadCounts(User $reader, array $rooms, array $expected): void
    {
        $service = app(ChatUnreadCountService::class);
        $individual = [];
        foreach ($rooms as $room) {
            $individual[$room->id] = $service->messageCountInRoom($room, $reader);
        }

        $this->assertSame([
            'messageCountInRoom' => $expected,
            'messageCountsByRoomForUser' => $expected,
            'roomCountForUser' => count(array_filter($expected)),
        ], [
            'messageCountInRoom' => $individual,
            'messageCountsByRoomForUser' => $service->messageCountsByRoomForUser($rooms, $reader),
            'roomCountForUser' => $service->roomCountForUser($reader),
        ]);
    }
}
