<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminDestroyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, bool}>
     */
    public static function threads(): array
    {
        return [
            '公開資格の未解決' => ['published', false],
            '公開資格の解決済み' => ['published', true],
            '下書き資格' => ['draft', false],
            'アーカイブ資格の解決済み' => ['archived', true],
        ];
    }

    #[DataProvider('threads')]
    public function test_admin_physically_deletes_any_thread(string $certificationState, bool $resolved): void
    {
        $factory = QaThread::factory()->for(Certification::factory()->{$certificationState}());
        $thread = ($resolved ? $factory->resolved() : $factory)->create();

        $this->actingAs($this->admin())->delete(route('admin.qa-board.destroy', $thread))
            ->assertRedirect(route('admin.qa-board.index'))
            ->assertSessionHas('success', '質問を削除しました。');

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
        $this->assertModelExists($thread->certification);
        $this->assertModelExists($thread->user);
        $this->get(route('admin.qa-board.index'))->assertOk()->assertSee('質問を削除しました。');
    }

    public function test_replies_are_cascaded_and_other_records_are_kept(): void
    {
        $thread = QaThread::factory()->create();
        $replies = [
            QaReply::factory()->for($thread, 'thread')->create(),
            QaReply::factory()->for($thread, 'thread')->for($thread->user)->create(),
            QaReply::factory()->for($thread, 'thread')->for(User::factory()->coach())->create(),
        ];
        $replies[0]->user->delete();
        $thread->user->delete();
        $other = QaReply::factory()->create();
        $users = User::withTrashed()->count();

        $this->actingAs($this->admin())->delete(route('admin.qa-board.destroy', $thread))
            ->assertRedirect(route('admin.qa-board.index'));

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseMissing('qa_replies', ['qa_thread_id' => $thread->id]);
        $this->assertModelExists($other);
        $this->assertModelExists($other->thread);
        $this->assertModelExists($thread->certification);
        // 削除を実行した管理者の 1 件だけが増える
        $this->assertSame($users + 1, User::withTrashed()->count());
    }

    public function test_reply_posted_after_the_authorization_check_is_deleted_together(): void
    {
        $thread = QaThread::factory()->create();
        $reply = null;
        Gate::after(function (User $user, string $ability) use ($thread, &$reply): void {
            if ($ability === 'delete') {
                $reply ??= QaReply::factory()->for($thread, 'thread')->create();
            }
        });

        $this->actingAs($this->admin())->delete(route('admin.qa-board.destroy', $thread))
            ->assertSessionHas('success', '質問を削除しました。');

        $this->assertNotNull($reply);
        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_thread_removed_after_the_authorization_check_is_not_found(): void
    {
        config(['app.debug' => false]);
        $thread = QaThread::factory()->create();
        $removed = false;
        Gate::after(function (User $user, string $ability) use ($thread, &$removed): void {
            if (! $removed && $ability === 'delete') {
                $removed = (bool) QaThread::query()->whereKey($thread->id)->delete();
            }
        });

        $this->actingAs($this->admin())->delete(route('admin.qa-board.destroy', $thread))
            ->assertNotFound()
            ->assertSee('ページが見つかりません')
            ->assertDontSee('No query results')
            ->assertSessionMissing('success');

        $this->assertTrue($removed);
    }

    public function test_thread_row_is_locked_before_deletion(): void
    {
        $thread = QaThread::factory()->create();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->actingAs($this->admin())->delete(route('admin.qa-board.destroy', $thread));

        $lock = $this->position($queries, '/from `qa_threads` .*for update$/');
        $delete = $this->position($queries, '/^delete from `qa_threads`/');
        $this->assertLessThan($delete, $lock);
    }

    public function test_certification_can_be_deleted_after_its_last_thread_is_removed(): void
    {
        $certification = Certification::factory()->draft()->create();
        $thread = QaThread::factory()->for($certification)->create();
        $admin = $this->admin();

        $this->actingAs($admin)->delete(route('admin.qa-board.destroy', $thread));
        $this->actingAs($admin)->delete(route('admin.certifications.destroy', $certification));

        $this->assertDatabaseMissing('certifications', ['id' => $certification->id]);
    }

    public function test_second_deletion_and_invalid_id_are_japanese_not_found(): void
    {
        config(['app.debug' => false]);
        $thread = QaThread::factory()->create();
        $this->actingAs($this->admin())->delete(route('admin.qa-board.destroy', $thread));

        foreach ([$thread->id, 'invalid-id'] as $id) {
            $this->delete(route('admin.qa-board.destroy', $id))
                ->assertNotFound()
                ->assertSee('ページが見つかりません')
                ->assertSee('お探しのページは存在しないか、移動した可能性があります。')
                ->assertSee('ダッシュボードへ戻る')
                ->assertDontSee('No query results')
                ->assertDontSee('QaThread');
        }
    }

    public function test_students_and_coaches_get_a_japanese_forbidden_page(): void
    {
        config(['app.debug' => false]);
        $thread = QaThread::factory()->create();

        foreach ([$thread->user, User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            $this->actingAs($user)->delete(route('admin.qa-board.destroy', $thread))
                ->assertForbidden()
                ->assertSee('アクセス権限がありません')
                ->assertSee('このページを表示する権限がありません。')
                ->assertSee('ダッシュボードへ戻る')
                ->assertDontSee('This action is unauthorized');
        }

        $this->assertModelExists($thread);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $thread = QaThread::factory()->create();

        $this->delete(route('admin.qa-board.destroy', $thread))->assertRedirect(route('login'));
        $this->assertModelExists($thread);
    }

    public function test_delete_button_is_shown_only_on_the_admin_page(): void
    {
        $thread = QaThread::factory()->for(Certification::factory()->draft())->create();
        QaReply::factory()->for($thread, 'thread')->create();

        $this->actingAs($this->admin())->get(route('admin.qa-board.show', $thread))
            ->assertOk()
            ->assertSee('action="'.route('admin.qa-board.destroy', $thread).'"', false)
            ->assertSee('この質問を削除しますか')
            ->assertDontSee(route('qa-board.edit', $thread))
            ->assertDontSee(route('qa-board.resolve', $thread));
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * @param list<string> $queries
     */
    private function position(array $queries, string $pattern): int
    {
        $matched = preg_grep($pattern, $queries);
        $this->assertNotEmpty($matched, $pattern);

        return array_key_first($matched);
    }
}
