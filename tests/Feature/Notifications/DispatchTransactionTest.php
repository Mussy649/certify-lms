<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Exceptions\Notification\NotificationPersistenceException;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class DispatchTransactionTest extends DispatchTestCase
{
    private const MAIL_FAILURE = 'Notification mail delivery failed（通知メールの送信に失敗しました）';

    private const PRIVATE_TITLE = 'PRIVATE_TITLE_731';

    private const PRIVATE_BODY = 'PRIVATE_BODY_731';

    private const CREDENTIAL_MARKER = 'SYNTHETIC_CREDENTIAL_731';

    /** @var list<MessageLogged> */
    private array $logs = [];

    /** @var list<string> */
    private array $attempts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['logging.default' => 'null']);
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logs[] = $event;
        });
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            $this->attempts[] = $event->message->getTo()[0]->getAddress();
        });
    }

    public function test_mail_waits_for_outer_business_commit_even_after_inner_commit(): void
    {
        [$certification, $coaches] = $this->audience();
        // RefreshDatabase のラップがレベル1。業務側がレベル1へ戻る時点で afterCommit が動く。
        $this->assertSame(1, DB::transactionLevel());
        $thread = DB::transaction(function () use ($certification) {
            $thread = DB::transaction(fn () => $this->postQuestion($certification));
            $this->assertSame(2, DB::transactionLevel());
            $this->assertDatabaseCount('notifications', 3);
            $this->assertSame([], $this->attempts);
            $this->assertCount(0, $this->outbox->messages());

            return $thread;
        });

        $this->assertSame(1, DB::transactionLevel());
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
        $this->assertEqualsCanonicalizing($coaches->pluck('email')->all(), $this->attempts);
        $this->assertCount(3, $this->outbox->messages());
        Queue::assertNothingPushed();
    }

    public function test_business_rollback_discards_saved_notifications_and_pending_mail(): void
    {
        [$certification] = $this->audience();
        $failure = new RuntimeException('business rollback');

        try {
            DB::transaction(function () use ($certification, $failure): void {
                $this->postQuestion($certification);
                $this->assertDatabaseCount('notifications', 3);
                $this->assertSame([], $this->attempts);
                throw $failure;
            });
            $this->fail('業務例外が伝播していません。');
        } catch (RuntimeException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertRolledBack();
    }

    public function test_second_insert_failure_propagates_and_rolls_back_first_notification_and_thread(): void
    {
        [$certification] = $this->audience();
        $inserted = [];
        $attempted = 0;
        DatabaseNotification::created(function (DatabaseNotification $row) use (&$inserted): void {
            $inserted[] = $row->id;
        });
        DatabaseNotification::creating(function (DatabaseNotification $row) use (&$inserted, &$attempted): void {
            // 1人目の保存後に2人目の主キーを衝突させ、実際の INSERT を失敗させる。
            if (++$attempted === 2) {
                $row->id = $inserted[0];
            }
        });

        try {
            DB::transaction(fn () => $this->postQuestion($certification));
            $this->fail('保存失敗が呼び出し元に通知されていません。');
        } catch (NotificationPersistenceException $e) {
            $this->assertStringNotContainsString(self::PRIVATE_TITLE, $e->getMessage());
        }

        $this->assertSame(2, $attempted);
        $this->assertCount(1, $inserted);
        $this->assertRolledBack();
        $this->assertSafeLog('Notification database save failed（通知のデータベース保存に失敗しました）');
    }

    public function test_second_mail_failure_preserves_database_continues_delivery_and_logs_safely(): void
    {
        [$certification, $coaches] = $this->audience();
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            if (count($this->attempts) === 2) {
                $address = $event->message->getTo()[0]->getAddress();
                throw new RuntimeException($address.' '.self::PRIVATE_BODY.' '.self::CREDENTIAL_MARKER);
            }
        });

        $thread = DB::transaction(fn () => $this->postQuestion($certification));

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseCount('notifications', 3);
        foreach ($coaches as $coach) {
            $this->assertSame($thread->id, $coach->unreadNotifications()->sole()->data['resource_id']);
        }
        $this->assertEqualsCanonicalizing($coaches->pluck('email')->all(), $this->attempts);
        $delivered = $this->outbox->messages()->map(
            fn ($sent) => $sent->getOriginalMessage()->getTo()[0]->getAddress()
        );
        $this->assertSame([$this->attempts[0], $this->attempts[2]], $delivered->all());
        $this->assertSafeLog(self::MAIL_FAILURE);
        Queue::assertNothingPushed();
    }

    private function audience(): array
    {
        $certification = Certification::factory()->published()->create();
        $coaches = User::factory()->coach()->count(3)->create();
        foreach ($coaches as $coach) {
            $this->assign($certification, $coach);
        }

        return [$certification, $coaches];
    }

    private function postQuestion(Certification $certification): QaThread
    {
        $thread = QaThread::factory()->for($certification)->create([
            'title' => self::PRIVATE_TITLE,
            'body' => self::PRIVATE_BODY,
        ]);
        $this->service->qaThreadPosted($thread);

        return $thread;
    }

    private function assertRolledBack(): void
    {
        $this->assertDatabaseMissing('qa_threads', ['title' => self::PRIVATE_TITLE]);
        $this->assertDatabaseCount('notifications', 0);
        // 次の正常コミットにも、取り消したメールが持ち越されないこと。
        DB::transaction(static fn () => null);
        $this->assertSame([], $this->attempts);
        $this->assertCount(0, $this->outbox->messages());
        Queue::assertNothingPushed();
    }

    private function assertSafeLog(string $message): void
    {
        $this->assertCount(1, collect($this->logs)->whereStrict('message', $message));
        foreach ($this->logs as $log) {
            $record = $log->message.print_r($log->context, true);
            foreach (['@', self::PRIVATE_TITLE, self::PRIVATE_BODY, self::CREDENTIAL_MARKER] as $forbidden) {
                $this->assertFalse(str_contains($record, $forbidden), 'ログに非公開情報が含まれています。');
            }
        }
    }
}
