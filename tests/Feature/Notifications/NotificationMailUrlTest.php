<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Events\ChatMessageSent;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use UnexpectedValueException;

/**
 * 通知メールのリンクは、操作したリクエストの Host ではなく APP_URL を基準にする。
 * 偽装した Host で実際の業務操作を行い、届くメールと保存データを確認する。
 */
class NotificationMailUrlTest extends DispatchTestCase
{
    private const SPOOFED = 'http://spoofed.example';

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([ChatMessageSent::class]);
        config(['app.url' => 'http://localhost:8000']);
    }

    public static function events(): array
    {
        return [
            'chat' => ['chat', 'chat_message_received', '/chat-rooms/'],
            'question' => ['question', 'qa_thread_posted', '/qa-board/'],
            'reply' => ['reply', 'qa_reply_received', '/qa-board/'],
            'meeting reserved' => ['reserve', 'meeting_reserved', '/meetings/'],
            'meeting canceled' => ['cancel', 'meeting_canceled', '/meetings/'],
        ];
    }

    #[DataProvider('events')]
    public function test_every_mail_link_ignores_the_request_host(string $event, string $type, string $path): void
    {
        [$recipient, $resourceId] = $this->operate($event);

        $this->assertMailLinks('http://localhost:8000', 'http://localhost:8000'.$path.$resourceId());
        $this->assertInbox($recipient, $type, $resourceId());
    }

    public static function appUrls(): array
    {
        return [
            'local' => ['http://localhost:8000', 'http://localhost:8000'],
            'evidence' => ['http://localhost:8001', 'http://localhost:8001'],
            'https' => ['https://lms.example.com', 'https://lms.example.com'],
            'trailing slash' => ['https://lms.example.com/', 'https://lms.example.com'],
            'sub path' => ['https://example.com/lms', 'https://example.com/lms'],
        ];
    }

    #[DataProvider('appUrls')]
    public function test_link_keeps_scheme_host_port_and_path_of_app_url(string $appUrl, string $root): void
    {
        config(['app.url' => $appUrl]);

        [, $resourceId] = $this->operate('chat');

        $this->assertMailLinks($appUrl, $root.'/chat-rooms/'.$resourceId());
    }

    public static function invalidAppUrls(): array
    {
        return [
            'empty' => [''],
            'no scheme' => ['localhost:8000'],
            'scheme relative' => ['//evil.example'],
            'not http' => ['javascript:alert(1)'],
            'with query' => ['https://lms.example.com/?next=1'],
        ];
    }

    #[DataProvider('invalidAppUrls')]
    public function test_invalid_app_url_sends_no_mail_but_keeps_business_data(string $appUrl): void
    {
        config(['app.url' => $appUrl]);
        Log::spy();

        [$recipient, $resourceId] = $this->operate('chat');

        $this->assertCount(0, $this->outbox->messages());
        $this->assertDatabaseCount('chat_messages', 1);
        $this->assertInbox($recipient, 'chat_message_received', $resourceId());
        Log::shouldHaveReceived('warning')->once()->with(
            'Notification mail delivery failed（通知メールの送信に失敗しました）',
            [
                'user_id' => $recipient->id,
                'notification_type' => 'chat_message_received',
                'exception' => UnexpectedValueException::class,
            ],
        );
    }

    /**
     * 偽装した Host で業務操作を 1 回行う。
     *
     * @return array{User, \Closure(): string} 受信者と、操作後に対象リソースの ID を返す関数
     */
    private function operate(string $event): array
    {
        $student = User::factory()->student()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://example.test/meeting']);
        $certification = Certification::factory()->published()->create();
        $this->assign($certification, $coach);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $slot = now()->next(Carbon::MONDAY)->setTime(10, 0);

        [$actor, $recipient, $uri, $input, $message, $resourceId] = match ($event) {
            'chat' => (function () use ($student, $coach, $enrollment): array {
                $room = ChatRoom::factory()->for($enrollment)->create();
                $this->joinRoom($room, $student);
                $this->joinRoom($room, $coach);
                $this->assertSame(2, ChatMember::where('chat_room_id', $room->id)->count());

                return [$student, $coach, "/chat-rooms/{$room->id}/messages", ['body' => '相談です'],
                    'メッセージを送信しました。', fn () => ChatMessage::sole()->chat_room_id];
            })(),
            'question' => [$student, $coach, '/qa-board',
                ['certification_id' => $certification->id, 'title' => '質問の件', 'body' => '本文です'],
                '質問を投稿しました。', fn () => QaThread::sole()->id],
            'reply' => (function () use ($student, $coach, $certification): array {
                $thread = QaThread::factory()->for($student)->for($certification)->create();

                return [$coach, $student, "/qa-board/{$thread->id}/replies", ['body' => '回答です'],
                    '回答を投稿しました。', fn () => QaReply::sole()->qa_thread_id];
            })(),
            'reserve' => (function () use ($student, $coach, $enrollment, $slot): array {
                CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

                return [$student, $coach, "/enrollments/{$enrollment->id}/meetings",
                    ['scheduled_at' => $slot->format('Y-m-d\TH:i:s'), 'topic' => '学習相談'],
                    '面談を予約しました。', fn () => Meeting::sole()->id];
            })(),
            'cancel' => (function () use ($student, $coach, $enrollment, $slot): array {
                $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)
                    ->create(['enrollment_id' => $enrollment->id, 'scheduled_at' => $slot]);

                return [$student, $coach, "/meetings/{$meeting->id}/cancel", [],
                    '面談をキャンセルしました。面談回数を返却しました。', fn () => $meeting->id];
            })(),
        };

        $this->actingAs($actor)->post(self::SPOOFED.$uri, $input)
            ->assertRedirect()
            ->assertSessionHas('success', $message);

        return [$recipient, $resourceId];
    }

    /** ヘッダー、本文ボタン、予備リンクの 3 か所と、テキスト版の全 URL を確認する */
    private function assertMailLinks(string $appUrl, string $actionUrl): void
    {
        $email = $this->outbox->messages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        preg_match_all('/href="([^"]*)"/', $html, $links);
        $this->assertSame([$appUrl, $actionUrl, $actionUrl], array_map('html_entity_decode', $links[1]));

        preg_match_all('#https?://[^\s\])<>"]+#', $text, $urls);
        $this->assertContains($actionUrl, $urls[0]);
        $this->assertSame([], array_values(array_diff($urls[0], [$appUrl, $actionUrl])));

        $this->assertStringNotContainsString('spoofed.example', $html.$text);
    }

    /** アプリ内通知の形式と対象 ID は変えない(URL を保存しない) */
    private function assertInbox(User $recipient, string $type, string $resourceId): void
    {
        $data = $recipient->unreadNotifications()->sole()->data;
        $this->assertEqualsCanonicalizing(['notification_type', 'title', 'message', 'resource_id'], array_keys($data));
        $this->assertSame($type, $data['notification_type']);
        $this->assertSame($resourceId, $data['resource_id']);
        $this->assertStringNotContainsString('http', implode(' ', $data));
    }
}
