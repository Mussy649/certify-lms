<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\UserRole;
use App\Mail\InvitationMail;
use App\Models\ChatMessage;
use App\Models\Invitation;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyReceivedNotification;
use App\Notifications\QaThreadPostedNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationMailLanguageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array', 'mail.mailers' => ['array' => ['transport' => 'array']]]);
        Mail::forgetMailers();
    }

    public static function events(): array
    {
        return [
            'chat' => ['chat', 'chat.show'],
            'question' => ['question', 'qa-board.show'],
            'reply' => ['reply', 'qa-board.show'],
            'reservation' => ['reservation', 'meetings.show'],
            'cancellation' => ['cancellation', 'meetings.show'],
        ];
    }

    #[DataProvider('events')]
    public function test_business_mail_has_japanese_instructions_in_both_formats(string $event, string $route): void
    {
        $student = new User(['email' => 'student@example.test', 'name' => '受講生']);
        $coach = new User(['email' => 'coach@example.test', 'name' => 'コーチ']);
        $recipient = $event === 'reply' ? $student : $coach;
        $id = (string) Str::ulid();
        $thread = (new QaThread(['title' => '学習計画']))->setRelation('user', $student);
        $thread->id = $id;
        $meeting = (new Meeting(['scheduled_at' => now()]))->setRelation('student', $student)
            ->setRelation('canceledBy', $student);
        $meeting->id = $id;

        $notification = match ($event) {
            'chat' => new ChatMessageReceivedNotification(
                (new ChatMessage(['chat_room_id' => $id]))->setRelation('sender', $student),
            ),
            'question' => new QaThreadPostedNotification($thread),
            'reply' => new QaReplyReceivedNotification(
                (new QaReply(['qa_thread_id' => $id]))->setRelation('thread', $thread),
            ),
            'reservation' => new MeetingReservedNotification($meeting),
            'cancellation' => new MeetingCanceledNotification($meeting),
        };

        $recipient->notifyNow($notification, ['mail']);

        $this->assertJapaneseMail('内容を確認する', route($route, $id));
    }

    public function test_password_reset_instructions_use_the_reset_button_label(): void
    {
        $user = new User(['email' => 'student@example.test']);
        $notification = new ResetPasswordNotification('sample');

        $user->notifyNow($notification, ['mail']);

        $this->assertJapaneseMail('パスワードを再設定する', $notification->toMail($user)->actionUrl);
    }

    public function test_invitation_keeps_its_own_instructions_and_localizes_the_footer(): void
    {
        $invitation = new Invitation([
            'email' => 'student@example.test',
            'role' => UserRole::Student,
            'expires_at' => now()->addDay(),
        ]);
        $invitation->id = (string) Str::ulid();
        $invitation->setRelation('invitedBy', null);
        $mail = new InvitationMail($invitation);

        Mail::send($mail);

        $this->assertJapaneseMail('アカウントを作成する', $mail->content()->with['url'], false);
    }

    private function assertJapaneseMail(string $label, string $url, bool $hasSubcopy = true): void
    {
        $message = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        foreach ([$message->getHtmlBody(), $message->getTextBody()] as $body) {
            $decoded = html_entity_decode($body);
            $this->assertStringContainsString($url, $decoded);
            $this->assertStringContainsString($label, $decoded);
            $this->assertStringNotContainsString("If you're having trouble", $decoded);
            $this->assertStringNotContainsString('All rights reserved.', $decoded);
            $this->assertStringContainsString('すべての権利を留保します。', $decoded);
            if ($hasSubcopy) {
                $this->assertStringContainsString(
                    "「{$label}」ボタンをクリックできない場合は、以下のURLをコピーしてブラウザのアドレスバーに貼り付けてください。",
                    $decoded,
                );
            } else {
                $this->assertStringNotContainsString('ボタンをクリックできない場合', $decoded);
            }
        }
    }
}
