<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Services\NotificationDispatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

abstract class DispatchTestCase extends TestCase
{
    use RefreshDatabase;

    protected NotificationDispatchService $service;

    protected ArrayTransport $outbox;

    protected function setUp(): void
    {
        parent::setUp();

        // 明示的に別の mailer が指定されても外部へ送信させない。
        config(['mail.default' => 'array', 'mail.mailers' => ['array' => ['transport' => 'array']]]);
        Mail::forgetMailers();
        $this->outbox = Mail::mailer()->getSymfonyTransport();
        Queue::fake();
        $this->service = app(NotificationDispatchService::class);
    }

    protected function assign(Certification $certification, User $coach, bool $former = false): void
    {
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $certification->created_by_user_id,
            'assigned_at' => now()->subDay(),
            'unassigned_at' => $former ? now() : null,
        ]);
    }

    protected function joinRoom(ChatRoom $room, User $user): void
    {
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $user->id]);
    }

    protected function chat(User $student, User $coach, User $sender, string $body = '質問です'): ChatMessage
    {
        $enrollment = Enrollment::factory()->for($student)->create();
        $this->assign($enrollment->certification, $coach);
        $room = ChatRoom::factory()->for($enrollment)->create();
        $this->joinRoom($room, $student);
        $this->joinRoom($room, $coach);

        return ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $sender->id,
            'body' => $body,
        ]);
    }

    protected function reply(QaThread $thread, User $author, string $body = '回答です'): QaReply
    {
        return QaReply::factory()->for($thread, 'thread')->for($author)->create(['body' => $body]);
    }

    protected function meeting(User $student, User $coach, ?User $canceledBy = null): Meeting
    {
        $enrollment = Enrollment::factory()->for($student)->create();
        $this->assign($enrollment->certification, $coach);
        $factory = Meeting::factory();

        return ($canceledBy ? $factory->canceled() : $factory->reserved())->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'canceled_by_user_id' => $canceledBy?->id,
        ]);
    }
}
