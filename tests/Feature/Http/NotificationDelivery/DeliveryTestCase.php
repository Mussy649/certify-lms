<?php

declare(strict_types=1);

namespace Tests\Feature\Http\NotificationDelivery;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

abstract class DeliveryTestCase extends TestCase
{
    use ChecksFailureNavigation;
    use RefreshDatabase;

    protected const ERROR = '処理を完了できませんでした。しばらく時間をおいて、もう一度お試しください。';

    private ArrayTransport $outbox;

    private array $writes = [];

    private array $attempts = [];

    private array $channels = [];

    protected bool $failSave = false;

    protected bool $failMail = false;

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
        $originalMail = config('mail');
        $originalLog = config('logging.default');
        $this->beforeApplicationDestroyed(function () use ($originalMail, $originalLog): void {
            Mail::forgetMailers();
            config(['mail' => $originalMail, 'logging.default' => $originalLog]);
        });
        config([
            'mail.default' => 'array',
            'mail.mailers' => ['array' => ['transport' => 'array']],
            'logging.default' => 'null',
        ]);
        Mail::forgetMailers();
        $this->outbox = Mail::mailer()->getSymfonyTransport();
        $this->assertSame(1, DB::transactionLevel());

        Event::listen(NotificationSending::class, function (NotificationSending $event): void {
            $this->channels[] = $event->channel;
        });
        DatabaseNotification::creating(function (DatabaseNotification $row): void {
            $this->writes[] = $row->getConnection()->transactionLevel();
            if ($this->failSave) {
                throw new RuntimeException('SQLSTATE synthetic_insert_failure');
            }
        });
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            $this->attempts[] = [$event->message->getTo()[0]->getAddress(), DB::transactionLevel()];
            if ($this->failMail && count($this->attempts) === 1) {
                throw new RuntimeException('synthetic_mail_failure');
            }
        });
    }

    protected function assignCoach(Certification $certification, bool $former = false): User
    {
        $coach = User::factory()->coach()->create(['meeting_url' => 'https://example.test/meeting']);
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
            'unassigned_at' => $former ? now() : null,
        ]);

        return $coach;
    }

    public static function mailOutcomes(): array
    {
        return ['success' => [false], 'first mail fails' => [true]];
    }

    protected function assertDelivered(string $type, string $resource, User ...$users): void
    {
        $count = count($users);
        $this->assertDatabaseCount('notifications', $count);
        $this->assertCount($count, $this->writes);
        // RefreshDatabase の外枠は 1。保存時は業務トランザクション内、メール時は外枠のみ。
        $this->assertGreaterThan(1, min($this->writes));
        $this->assertSame(1, DB::transactionLevel());
        $this->assertSame([...array_fill(0, $count, 'database'), ...array_fill(0, $count, 'mail')], $this->channels);
        foreach ($users as $user) {
            $row = $user->unreadNotifications()->sole();
            $this->assertSame($type, $row->data['notification_type']);
            $this->assertSame($resource, $row->data['resource_id']);
        }
        $this->assertEqualsCanonicalizing(array_map(fn (User $user) => $user->email, $users), array_column($this->attempts, 0));
        $this->assertSame(array_fill(0, $count, 1), array_column($this->attempts, 1));
        $delivered = $this->outbox->messages()->map(fn ($mail) => $mail->getOriginalMessage()->getTo()[0]->getAddress());
        $this->assertSame(array_slice(array_column($this->attempts, 0), (int) $this->failMail), $delivered->values()->all());
    }

    protected function assertSilent(): void
    {
        $this->assertSame([], $this->channels);
        $this->assertSame([], $this->writes);
        $this->assertNoDelivery();
    }

    protected function assertNoDelivery(): void
    {
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame([], $this->attempts);
        $this->assertCount(0, $this->outbox->messages());
    }

    protected function assertSaveFailure(TestResponse $response, string $back, array $input = []): TestResponse
    {
        $response->assertRedirect($back)->assertSessionHas('error', self::ERROR)->assertSessionMissing('success');
        $this->assertSame(['database'], $this->channels);
        $this->assertCount(1, $this->writes);
        $this->assertGreaterThan(1, $this->writes[0]);
        $this->assertSame(1, DB::transactionLevel());
        $this->assertNoDelivery();
        $page = $this->get($back)->assertOk()->assertSeeText(self::ERROR);
        foreach (['SQLSTATE', 'synthetic_insert_failure', 'NotificationPersistenceException', 'RuntimeException', 'insert into', 'Stack trace'] as $detail) {
            $page->assertDontSee($detail);
        }

        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new DOMXPath($document);
        foreach ($input as $name => $value) {
            $selector = match ($name) {
                'certification_id' => '//select[@name="certification_id"]/option[@selected]/@value',
                'title', 'scheduled_at' => "//input[@name='$name']/@value",
                default => "//textarea[@name='$name']",
            };
            $fields = $xpath->query($selector);
            $this->assertSame(1, $fields->length, $name);
            $this->assertSame($value, trim($fields->item(0)->textContent), $name);
        }

        return $page;
    }
}
