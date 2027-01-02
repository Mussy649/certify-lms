<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Events\ChatMessageSent;
use App\Models\User;
use Database\Seeders\CertificationCategorySeeder;
use Database\Seeders\CertificationSeeder;
use Database\Seeders\ChatSeeder;
use Database\Seeders\EnrollmentSeeder;
use Database\Seeders\MentoringSeeder;
use Database\Seeders\NotificationDemoDataSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\QaBoardSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

abstract class NotificationSeederTestCase extends TestCase
{
    use RefreshDatabase;

    private int $attempts = 0;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertFalse(app()->configurationIsCached());
        $connection = DB::connection();
        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame('testing', $connection->getDatabaseName());
        foreach ([$connection->getPdo(), $connection->getReadPdo()] as $pdo) {
            $this->assertSame('testing', $pdo->query('SELECT DATABASE()')->fetchColumn());
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'broadcasting.default' => 'null',
            'broadcasting.connections' => ['null' => ['driver' => 'null']],
            'mail.default' => 'array',
            'mail.mailers' => ['array' => ['transport' => 'array']],
        ]);
        Mail::forgetMailers();
        $this->assertInstanceOf(ArrayTransport::class, Mail::mailer()->getSymfonyTransport());
        Queue::fake();
        Event::fake([ChatMessageSent::class]);
        Event::listen(MessageSending::class, function (): void {
            $this->attempts++;
        });
        Event::listen(NotificationSending::class, function (NotificationSending $event): void {
            if ($event->channel === 'mail') {
                $this->attempts++;
            }
        });
    }

    protected function assertNoDispatch(): void
    {
        $this->assertSame(0, $this->attempts);
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        Event::assertNotDispatched(ChatMessageSent::class);
        Queue::assertNothingPushed();
    }

    protected function seedBusinessData(): void
    {
        $this->seed([
            UserSeeder::class,
            PlanSeeder::class,
            CertificationCategorySeeder::class,
            CertificationSeeder::class,
            EnrollmentSeeder::class,
            MentoringSeeder::class,
            ChatSeeder::class,
            QaBoardSeeder::class,
        ]);
        $this->assertDatabaseCount('notifications', 0);
    }

    protected function seedNotifications(): void
    {
        $this->seed([NotificationDemoDataSeeder::class, NotificationSeeder::class]);
        $this->assertNoDispatch();
    }

    protected function recipient(string $role): User
    {
        return User::where('email', $role.'@certify-lms.test')->sole();
    }

    protected function snapshot(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->mapWithKeys(
            fn ($row) => [$row->id => (array) $row]
        )->all();
    }
}
