<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * QaReply モデルのリレーション・削除規則・外部キー制約と Factory を検証する Unit テスト。
 */
class QaReplyTest extends TestCase
{
    use RefreshDatabase;

    public function test_relations_return_parent_thread_and_author(): void
    {
        $thread = QaThread::factory()->create();
        $coach = User::factory()->coach()->create();

        $reply = QaReply::factory()->for($thread, 'thread')->for($coach)->create();

        $this->assertTrue(Str::isUlid($reply->id));
        $this->assertTrue($reply->thread->is($thread));
        $this->assertTrue($reply->user->is($coach));
    }

    public function test_factory_states_set_author_role_and_status(): void
    {
        $student = QaReply::factory()->fromStudent()->create()->user;
        $coach = QaReply::factory()->fromCoach()->create()->user;

        $this->assertSame(UserRole::Student, $student->role);
        $this->assertSame(UserStatus::InProgress, $student->status);
        $this->assertSame(UserRole::Coach, $coach->role);
        $this->assertSame(UserStatus::InProgress, $coach->status);
    }

    public function test_deleting_reply_keeps_thread_and_other_replies(): void
    {
        $thread = QaThread::factory()->create();
        [$deleted, $kept] = QaReply::factory()->count(2)->for($thread, 'thread')->create();

        $deleted->delete();

        $this->assertDatabaseMissing('qa_replies', ['id' => $deleted->id]);
        $this->assertDatabaseHas('qa_replies', ['id' => $kept->id]);
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }

    public function test_reply_remains_without_user_data_after_author_is_soft_deleted(): void
    {
        $reply = QaReply::factory()->create();
        $authorId = $reply->user_id;

        $reply->user->delete();

        $reply->refresh();
        $this->assertSame($authorId, $reply->user_id);
        $this->assertNull($reply->user);
    }

    public function test_reply_requires_existing_thread(): void
    {
        $missingThreadId = (string) Str::ulid();

        $this->assertForeignKeyViolation(
            1452,
            'qa_replies_qa_thread_id_foreign',
            fn () => QaReply::factory()->create(['qa_thread_id' => $missingThreadId]),
        );

        $this->assertDatabaseMissing('qa_replies', ['qa_thread_id' => $missingThreadId]);
    }

    public function test_author_with_reply_cannot_be_force_deleted(): void
    {
        $reply = QaReply::factory()->create();
        $author = $reply->user;

        $this->assertForeignKeyViolation(
            1451,
            'qa_replies_user_id_foreign',
            fn () => $author->forceDelete(),
        );

        $this->assertDatabaseHas('users', ['id' => $author->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('qa_replies', ['id' => $reply->id, 'user_id' => $author->id]);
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
