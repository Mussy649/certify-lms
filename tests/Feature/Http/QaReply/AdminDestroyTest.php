<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\UseCases\Dashboard\FetchCoachDashboardAction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminDestroyTest extends TestCase
{
    use QaReplyTestHelpers;
    use RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function authors(): array
    {
        return ['受講生' => ['student'], 'コーチ' => ['coach'], '自己回答' => ['self'], '退会者' => ['withdrawn']];
    }

    #[DataProvider('authors')]
    public function test_admin_physically_deletes_any_reply(string $author): void
    {
        $thread = QaThread::factory()->resolved()->for(Certification::factory()->archived())->create();
        $user = match ($author) {
            'self' => $thread->user,
            'coach' => User::factory()->coach()->create(),
            default => User::factory()->student()->create(),
        };
        $reply = $this->replyBy($user, $thread);
        $other = $this->replyBy(User::factory()->student()->create(), $thread);
        if ($author === 'withdrawn') {
            $user->delete();
        }
        $before = $thread->fresh()->getAttributes();

        $this->actingAs($this->admin())->delete(route('admin.qa-board.replies.destroy', $this->params($reply)))
            ->assertRedirect(route('admin.qa-board.show', $thread))
            ->assertSessionHas('success', '回答を削除しました。');

        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
        $this->assertModelExists($other);
        $this->assertSame($before, $thread->fresh()->getAttributes());
        $this->assertModelExists($thread->certification);
        $this->assertNotNull(User::withTrashed()->find($user->id));
        $this->get(route('admin.qa-board.show', $thread))->assertOk()->assertSee('回答を削除しました。');
    }

    public function test_deleting_the_last_reply_restores_the_unanswered_state_and_owner_permission(): void
    {
        $thread = QaThread::factory()->create();
        $coach = $this->assignedCoach($thread);
        $reply = $this->replyBy(User::factory()->student()->create(), $thread);
        $unanswered = fn () => app(FetchCoachDashboardAction::class)($coach)->unansweredQaCount;
        $this->assertSame(0, $unanswered());
        $this->assertFalse($thread->user->can('delete', $thread));

        $this->actingAs($this->admin())->delete(route('admin.qa-board.replies.destroy', $this->params($reply)));

        $this->assertSame(1, $unanswered());
        $this->assertTrue($thread->user->can('delete', $thread));
        $this->get(route('admin.qa-board.show', $thread))->assertSee('未回答')->assertSee('0 件');
    }

    public function test_deleting_the_last_reply_keeps_a_resolved_thread_resolved(): void
    {
        $thread = QaThread::factory()->resolved()->create();
        $reply = $this->replyBy(User::factory()->student()->create(), $thread);

        $this->actingAs($this->admin())->delete(route('admin.qa-board.replies.destroy', $this->params($reply)));

        $this->get(route('admin.qa-board.show', $thread))
            ->assertSee('解決済')->assertSee('0 件')->assertDontSee('未回答');
        $this->assertNotNull($thread->fresh()->resolved_at);
    }

    public function test_reply_of_another_thread_is_not_found(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $thread = QaThread::factory()->create();

        $this->actingAs($this->admin())
            ->delete(route('admin.qa-board.replies.destroy', ['thread' => $thread, 'reply' => $reply]))
            ->assertNotFound();

        $this->assertModelExists($reply);
    }

    public function test_missing_records_are_japanese_not_found(): void
    {
        config(['app.debug' => false]);
        $reply = $this->replyBy(User::factory()->student()->create());
        $this->actingAs($this->admin());

        foreach ([
            ['thread' => $reply->thread, 'reply' => 'invalid-id'],
            ['thread' => 'invalid-id', 'reply' => $reply],
        ] as $params) {
            $this->delete(route('admin.qa-board.replies.destroy', $params))
                ->assertNotFound()
                ->assertSee('ページが見つかりません')
                ->assertSee('ダッシュボードへ戻る')
                ->assertDontSee('No query results');
        }

        $this->assertModelExists($reply);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function removals(): array
    {
        return ['回答' => ['reply'], '親質問' => ['thread']];
    }

    #[DataProvider('removals')]
    public function test_target_removed_after_the_authorization_check_is_not_found(string $target): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $removed = false;
        Gate::after(function (User $user, string $ability) use ($reply, $target, &$removed): void {
            if (! $removed && $ability === 'delete') {
                $removed = (bool) ($target === 'reply'
                    ? QaReply::query()->whereKey($reply->id)->delete()
                    : QaThread::query()->whereKey($reply->qa_thread_id)->delete());
            }
        });

        $this->actingAs($this->admin())->delete(route('admin.qa-board.replies.destroy', $this->params($reply)))
            ->assertNotFound()
            ->assertSessionMissing('success');

        $this->assertTrue($removed);
    }

    public function test_thread_is_locked_before_the_reply(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_ends_with($query->sql, 'for update')) {
                $locks[] = str_contains($query->sql, 'from `qa_replies`') ? 'reply' : 'thread';
            }
        });

        $this->actingAs($this->admin())->delete(route('admin.qa-board.replies.destroy', $this->params($reply)));

        $this->assertSame(['thread', 'reply'], $locks);
    }

    public function test_students_and_coaches_cannot_use_the_admin_route(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());

        foreach ([$reply->user, $reply->thread->user, $this->assignedCoach($reply->thread)] as $user) {
            $this->actingAs($user)->delete(route('admin.qa-board.replies.destroy', $this->params($reply)))
                ->assertForbidden();
        }

        $this->assertModelExists($reply);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());

        $this->delete(route('admin.qa-board.replies.destroy', $this->params($reply)))
            ->assertRedirect(route('login'));
        $this->assertModelExists($reply);
    }

    public function test_queries_do_not_grow_with_the_number_of_replies(): void
    {
        $thread = QaThread::factory()->create();
        $admin = $this->admin();
        $this->replyBy(User::factory()->student()->create(), $thread);
        $one = $this->countShowQueries($admin, $thread);

        foreach (range(1, 8) as $ignored) {
            $this->replyBy(User::factory()->student()->create(), $thread);
        }
        $this->replyBy(User::factory()->coach()->create(), $thread);
        $withdrawn = $this->replyBy(User::factory()->student()->create(), $thread);
        $withdrawn->user->delete();

        $this->assertSame($one, $this->countShowQueries($admin, $thread));
    }

    private function countShowQueries(User $admin, QaThread $thread): int
    {
        $this->actingAs($admin->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('admin.qa-board.show', $thread))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }
}
