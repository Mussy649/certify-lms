<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\QaThread;
use App\Models\User;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use LogicException;
use RuntimeException;

class DispatchTransactionBoundaryTest extends DispatchTestCase
{
    public function test_dispatch_requires_a_transaction_on_the_notification_write_connection(): void
    {
        $thread = QaThread::factory()->create();
        $coaches = User::factory()->coach()->count(2)->create();
        foreach ($coaches as $coach) {
            $this->assign($thread->certification, $coach);
        }

        $notifications = [];
        $addresses = [];
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$notifications): void {
            $notifications[] = $event->channel;
        });
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$addresses): void {
            $addresses[] = $event->message->getTo()[0]->getAddress();
        });

        $this->assertRejectedOutsideTransaction($thread, 2);

        $this->assertSame([], $notifications);
        $this->assertSame([], $addresses);
        $this->assertCount(0, $this->outbox->messages());
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();

        // 同じ質問と受信者で、通常の業務トランザクション内なら両チャネルが動く。
        DB::transaction(function () use ($thread, &$addresses): void {
            $this->service->qaThreadPosted($thread);
            $this->assertDatabaseCount('notifications', 2);
            $this->assertSame([], $addresses);
        });

        foreach ($coaches as $coach) {
            $this->assertSame($thread->id, $coach->unreadNotifications()->sole()->data['resource_id']);
        }
        $this->assertEqualsCanonicalizing($coaches->pluck('email')->all(), $addresses);
        $this->assertCount(2, $this->outbox->messages());
        Queue::assertNothingPushed();
    }

    public function test_empty_audience_still_requires_transaction_and_sends_nothing(): void
    {
        $thread = QaThread::factory()->create();
        $attempts = 0;
        Event::listen([NotificationSending::class, MessageSending::class], function () use (&$attempts): void {
            $attempts++;
        });

        $this->assertRejectedOutsideTransaction($thread, 0);
        $this->assertSame(0, $attempts);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();

        DB::transaction(fn () => $this->service->qaThreadPosted($thread));

        $this->assertSame(0, $attempts);
        $this->assertCount(0, $this->outbox->messages());
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();
    }

    private function assertRejectedOutsideTransaction(QaThread $thread, int $expectedCoaches): void
    {
        $original = DB::getDefaultConnection();
        $wrapped = DB::connection();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', $wrapped->getDriverName());
        $this->assertSame('testing', $wrapped->getDatabaseName());
        $this->assertSame(1, $wrapped->transactionLevel());

        // 未コミットの受信者を参照できるよう、読み取りだけ元の接続を使う。
        // 書き込みは独立した PDO とし、防御が退行しても変更 SQL は実行させない。
        $name = 'notification_boundary';
        $connections = config('database.connections');
        $this->assertArrayNotHasKey($name, $connections);
        $this->assertArrayNotHasKey($name, DB::getConnections());
        config(["database.connections.$name" => [...$wrapped->getConfig(), 'name' => $name]]);
        $writes = 0;
        try {
            $outside = DB::connection($name);
            $outside->setReadPdo($wrapped->getPdo());
            $this->assertNotSame($wrapped->getPdo(), $outside->getPdo());
            foreach ([$outside->getPdo(), $outside->getReadPdo()] as $pdo) {
                $this->assertSame('mysql', $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
                $this->assertSame('testing', $pdo->query('SELECT DATABASE()')->fetchColumn());
            }
            $outside->beforeExecuting(function (string $sql) use (&$writes): void {
                if (! preg_match('/^\s*select\b/i', $sql)) {
                    $writes++;
                    throw new RuntimeException('テスト用の独立接続では更新を禁止しています。');
                }
            });
            DB::setDefaultConnection($name);
            $this->assertSame($outside, (new User)->getConnection());
            $this->assertSame(0, $outside->transactionLevel());
            $this->assertFalse($outside->getPdo()->inTransaction());
            $this->assertSame($expectedCoaches, QaThread::findOrFail($thread->id)->certification->coaches()->count());

            try {
                $this->service->qaThreadPosted($thread);
                $this->fail('トランザクション外での配信が拒否されませんでした。');
            } catch (LogicException $e) {
                $this->assertSame(LogicException::class, $e::class);
                $this->assertMatchesRegularExpression('/transaction|トランザクション/i', $e->getMessage());
            }
            $this->assertSame(0, $writes);
            $this->assertSame(0, $outside->transactionLevel());
        } finally {
            DB::setDefaultConnection($original);
            DB::purge($name);
            config(['database.connections' => $connections]);
        }

        $this->assertSame($original, DB::getDefaultConnection());
        $this->assertArrayNotHasKey($name, DB::getConnections());
        $this->assertTrue($connections === config('database.connections'));
        $this->assertSame($wrapped, DB::connection());
        $this->assertSame(1, $wrapped->transactionLevel());
        $this->assertTrue($wrapped->getPdo()->inTransaction());
    }
}
