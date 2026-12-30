<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * QaThread モデルの DB 初期値・Cast・リレーション・削除規則と Factory を検証する Unit テスト。
 */
class QaThreadTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_creates_open_thread_by_default(): void
    {
        $thread = QaThread::factory()->create()->refresh();

        $this->assertTrue(Str::isUlid($thread->id));
        $this->assertSame(QaThreadStatus::Open, $thread->status);
        $this->assertNull($thread->resolved_at);
        $this->assertSame(CertificationStatus::Published, $thread->certification->status);
        $this->assertSame(UserRole::Student, $thread->user->role);
        $this->assertSame(UserStatus::InProgress, $thread->user->status);
    }

    public function test_database_defaults_to_unresolved(): void
    {
        $id = (string) Str::ulid();

        DB::table('qa_threads')->insert([
            'id' => $id,
            'certification_id' => Certification::factory()->published()->create()->id,
            'user_id' => User::factory()->student()->create()->id,
            'title' => 'title',
            'body' => 'body',
        ]);

        $row = DB::table('qa_threads')->where('id', $id)->first();
        $this->assertSame('unresolved', $row->status);
        $this->assertNull($row->resolved_at);
    }

    public function test_resolved_state_casts_status_and_resolved_at(): void
    {
        $thread = QaThread::factory()->resolved()->create()->refresh();

        $this->assertSame(QaThreadStatus::Resolved, $thread->status);
        $this->assertInstanceOf(Carbon::class, $thread->resolved_at);
    }

    public function test_open_state_clears_resolved_at(): void
    {
        $thread = QaThread::factory()->resolved()->open()->create()->refresh();

        $this->assertSame(QaThreadStatus::Open, $thread->status);
        $this->assertNull($thread->resolved_at);
    }

    public function test_factory_does_not_create_extra_records_for_given_parents(): void
    {
        $student = User::factory()->student()->create();
        $certification = Certification::factory()->published()->create();
        $userCount = User::count();
        $certificationCount = Certification::count();

        $thread = QaThread::factory()->for($student)->for($certification)->create();

        $this->assertTrue($thread->user->is($student));
        $this->assertTrue($thread->certification->is($certification));
        $this->assertSame($userCount, User::count());
        $this->assertSame($certificationCount, Certification::count());
    }

    public function test_replies_relation_returns_only_own_replies(): void
    {
        $thread = QaThread::factory()->create();
        $this->assertCount(0, $thread->replies);

        QaReply::factory()->count(2)->for($thread, 'thread')->create();
        QaReply::factory()->create();

        $this->assertCount(2, $thread->refresh()->replies);
    }

    public function test_open_status_query_without_replies_returns_unanswered_threads(): void
    {
        $unanswered = QaThread::factory()->create();
        QaThread::factory()->resolved()->create();
        QaReply::factory()->create();

        $threads = QaThread::query()
            ->where('status', QaThreadStatus::Open)
            ->whereDoesntHave('replies')
            ->get();

        $this->assertSame([$unanswered->id], $threads->pluck('id')->all());
    }

    public function test_deleting_thread_cascades_to_its_replies_only(): void
    {
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        $otherReply = QaReply::factory()->create();

        $thread->delete();

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
        $this->assertDatabaseHas('qa_replies', ['id' => $otherReply->id]);
    }

    public function test_certification_with_thread_cannot_be_force_deleted(): void
    {
        $thread = QaThread::factory()->create();
        $certification = $thread->certification;

        $this->assertForeignKeyViolation(
            1451,
            'qa_threads_certification_id_foreign',
            fn () => $certification->delete(),
        );

        $this->assertDatabaseHas('certifications', ['id' => $certification->id]);
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }

    public function test_author_with_thread_cannot_be_force_deleted(): void
    {
        $thread = QaThread::factory()->create();
        $author = $thread->user;

        $this->assertForeignKeyViolation(
            1451,
            'qa_threads_user_id_foreign',
            fn () => $author->forceDelete(),
        );

        $this->assertDatabaseHas('users', ['id' => $author->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id, 'user_id' => $author->id]);
    }

    public function test_thread_remains_without_user_data_after_author_is_soft_deleted(): void
    {
        $thread = QaThread::factory()->create();
        $authorId = $thread->user_id;

        $thread->user->delete();

        $thread->refresh();
        $this->assertSame($authorId, $thread->user_id);
        $this->assertNull($thread->user);
    }

    private function assertForeignKeyViolation(int $errorCode, string $constraint, Closure $operation): void
    {
        try {
            $operation();
        } catch (QueryException $e) {
            $this->assertSame($errorCode, $e->errorInfo[1]);
            $this->assertStringContainsString("CONSTRAINT `{$constraint}`", $e->errorInfo[2]);

            return;
        }

        $this->fail("外部キー制約 {$constraint} の違反が発生しませんでした。");
    }
}
