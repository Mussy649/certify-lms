<?php

declare(strict_types=1);

namespace Tests\Feature\Http\NotificationDelivery;

use App\Events\ChatMessageSent;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

class ChatDeliveryTest extends DeliveryTestCase
{
    private ChatRoom $room;

    private User $student;

    private User $coach;

    private User $second;

    private ChatMember $senderMember;

    private const INPUT = ['body' => '試験の進め方を相談したいです'];

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([ChatMessageSent::class]);
        $certification = Certification::factory()->published()->create();
        $this->student = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($this->student)->for($certification)->learning()->create();
        $this->room = ChatRoom::factory()->for($enrollment)->create();
        $this->coach = $this->assignCoach($certification);
        $this->second = $this->assignCoach($certification);
        $former = $this->assignCoach($certification, former: true);
        foreach ([$this->coach, $this->second, $former] as $coach) {
            ChatMember::factory()->create(['chat_room_id' => $this->room->id, 'user_id' => $coach->id]);
        }
        $this->senderMember = ChatMember::factory()->create([
            'chat_room_id' => $this->room->id,
            'user_id' => $this->student->id,
            'last_read_at' => now()->subDay(),
        ]);
    }

    #[DataProvider('mailOutcomes')]
    public function test_student_message_reaches_current_coaches_and_broadcasts_once(bool $failure): void
    {
        $this->failMail = $failure;
        $this->send($this->student);
        $this->assertTrue($this->senderMember->fresh()->last_read_at->gt($this->senderMember->last_read_at));
        $this->assertDelivered('chat_message_received', $this->room->id, $this->coach, $this->second);
    }

    public function test_coach_message_reaches_student_and_other_coach(): void
    {
        $this->send($this->coach);
        $this->assertDelivered('chat_message_received', $this->room->id, $this->student, $this->second);
    }

    private function send(User $sender): void
    {
        $this->actingAs($sender)->post(route('chat.storeMessage', $this->room), self::INPUT)
            ->assertRedirect(route('chat.show', $this->room))
            ->assertSessionHas('success', 'メッセージを送信しました。');
        $message = ChatMessage::sole();
        $this->assertSame($sender->id, $message->sender_user_id);
        $this->assertSame(self::INPUT['body'], $message->body);
        Event::assertDispatchedTimes(ChatMessageSent::class, 1);
        Event::assertDispatched(ChatMessageSent::class, fn ($event) => $event->message->is($message));
    }

    #[DataProvider('resourceNavigationContexts')]
    public function test_save_failure_restores_read_time_and_composer_without_broadcast(string $context): void
    {
        $this->failSave = true;
        $back = route('chat.show', $this->room);
        $this->actingAs($this->student);
        $this->prepareNavigation($context, $back, $this->room->id);
        if ($context === 'history') {
            $this->senderMember->refresh();
            $this->travel(1)->minute();
        }
        $response = $this->postWithNavigation($context, route('chat.storeMessage', $this->room), self::INPUT);
        // チャット画面の再表示でも既読になるため GET 前に比較する。
        $this->assertSame($this->senderMember->fresh()->last_read_at->timestamp, $this->senderMember->last_read_at->timestamp);
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessageSent::class);
        $this->assertSaveFailure($response, $back, self::INPUT);
    }

    public static function filterSources(): array
    {
        return [['referer'], ['history']];
    }

    #[DataProvider('filterSources')]
    public function test_coach_returns_to_filtered_room_after_save_failure(string $context): void
    {
        $this->failSave = true;
        $filters = [
            'filter' => 'unread',
            'certification_id' => $this->room->enrollment->certification_id,
            'keyword' => '学習相談',
        ];
        // GET 履歴は Symfony がクエリのキーをソートして保存する。
        $query = $filters;
        ksort($query);
        $back = route('chat.show', ['room' => $this->room, ...$query]);
        $this->actingAs($this->coach);
        $this->prepareNavigation($context, $back);
        $response = $this->postWithNavigation($context, route('chat.storeMessage', $this->room), self::INPUT);
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessageSent::class);
        $page = $this->assertSaveFailure($response, $back, self::INPUT);
        $this->assertSame($filters, $page->viewData('coachFilters'));
        $page->assertSee('value="'.$filters['keyword'].'"', false);
    }

    public function test_invalid_body_does_not_notify(): void
    {
        $this->actingAs($this->student)->post(route('chat.storeMessage', $this->room), ['body' => ''])
            ->assertSessionHasErrors('body');
        $this->assertRejected();
    }

    public function test_non_member_cannot_trigger_delivery(): void
    {
        $this->actingAs(User::factory()->student()->create())->post(route('chat.storeMessage', $this->room), self::INPUT)
            ->assertForbidden();
        $this->assertRejected();
    }

    private function assertRejected(): void
    {
        $this->assertDatabaseCount('chat_messages', 0);
        Event::assertNotDispatched(ChatMessageSent::class);
        $this->assertSilent();
    }
}
