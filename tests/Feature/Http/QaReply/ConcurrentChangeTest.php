<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Enums\CertificationStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\UseCases\Certification\DestroyAction as DestroyCertification;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 認可の後にデータが変化した場合の挙動。認可の直後に変更を差し込んで順序を再現する(接続は 1 本)。
 */
class ConcurrentChangeTest extends TestCase
{
    use QaReplyTestHelpers;
    use RefreshDatabase;

    private const UNAVAILABLE = 'この資格は現在公開されていないため、回答を操作できません。';

    /**
     * @return array<string, array{string, string}>
     */
    public static function operations(): array
    {
        return ['投稿' => ['create', 'post'], '更新' => ['update', 'patch'], '削除' => ['delete', 'delete']];
    }

    #[DataProvider('operations')]
    public function test_removed_thread_is_not_found(string $ability, string $method): void
    {
        [$reply, $url] = $this->prepare($ability);
        $this->afterAuthorizing($ability, fn () => QaThread::query()->whereKey($reply->qa_thread_id)->delete());

        $this->{$method}($url, ['body' => 'x'])->assertNotFound()->assertSessionMissing('success');

        $this->assertDatabaseCount('qa_replies', 0);
    }

    #[DataProvider('operations')]
    public function test_unpublished_certification_returns_to_the_list(string $ability, string $method): void
    {
        [$reply, $url] = $this->prepare($ability);
        $this->afterAuthorizing($ability, fn () => Certification::query()
            ->whereKey($reply->thread->certification_id)
            ->update(['status' => CertificationStatus::Draft->value]));

        $this->assertBlocked($method, $url, $reply, self::UNAVAILABLE);
    }

    #[DataProvider('operations')]
    public function test_unpublished_certification_is_a_json_conflict(string $ability, string $method): void
    {
        [$reply, $url] = $this->prepare($ability);
        $before = QaReply::query()->get()->toArray();
        $this->afterAuthorizing($ability, fn () => Certification::query()
            ->whereKey($reply->thread->certification_id)
            ->update(['status' => CertificationStatus::Draft->value]));

        $this->{$method.'Json'}($url, ['body' => 'x'])
            ->assertStatus(409)
            ->assertJsonPath('message', self::UNAVAILABLE);

        $this->assertSame($before, QaReply::query()->get()->toArray());
    }

    #[DataProvider('operations')]
    public function test_unassigned_coach_returns_to_the_list(string $ability, string $method): void
    {
        [$reply, $url] = $this->prepare($ability, coach: true);
        $this->afterAuthorizing($ability, fn () => CertificationCoachAssignment::query()->update(['unassigned_at' => now()]));

        $this->assertBlocked($method, $url, $reply, '担当資格から外れたため、回答を操作できません。');
    }

    public function test_unassigned_coach_gets_a_json_conflict(): void
    {
        [$reply, $url] = $this->prepare('create', coach: true);
        $this->afterAuthorizing('create', fn () => CertificationCoachAssignment::query()->update(['unassigned_at' => now()]));

        $this->postJson($url, ['body' => 'x'])
            ->assertStatus(409)
            ->assertJsonPath('message', '担当資格から外れたため、回答を操作できません。');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function operationsOnReply(): array
    {
        return [
            '編集画面' => ['update', 'get', 'qa-board.replies.edit'],
            '更新' => ['update', 'patch', 'qa-board.replies.update'],
            '削除' => ['delete', 'delete', 'qa-board.replies.destroy'],
        ];
    }

    /**
     * ルートの Model Binding が済んだ後、最初の認可の直前に親質問が削除された場合。
     */
    #[DataProvider('operationsOnReply')]
    public function test_thread_removed_before_authorization_is_not_found(string $ability, string $method, string $route): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $url = route($route, $this->params($reply));
        $removed = false;
        Gate::before(function (User $user, string $checked) use ($ability, $reply, &$removed): void {
            if (! $removed && $checked === $ability) {
                $removed = (bool) QaThread::query()->whereKey($reply->qa_thread_id)->delete();
            }
        });

        $this->actingAs($reply->user)->{$method}($url, ['body' => 'x'])
            ->assertNotFound()
            ->assertSessionMissing('success');

        $this->assertTrue($removed, '認可の直前に親質問を削除できていません。');
        $this->assertDatabaseMissing('qa_threads', ['id' => $reply->qa_thread_id]);
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    /**
     * 認可で親質問を取得した後、資格を取得する前に、質問と資格の両方が削除された場合。
     */
    #[DataProvider('operationsOnReply')]
    public function test_thread_and_certification_removed_during_authorization_is_not_found(string $ability, string $method, string $route): void
    {
        config(['app.debug' => false]);
        $certification = Certification::factory()->draft()->create();
        $reply = $this->replyBy(
            User::factory()->student()->create(),
            QaThread::factory()->for($certification)->create(),
        );
        $url = route($route, $this->params($reply));
        $removed = false;
        DB::listen(function (QueryExecuted $query) use ($reply, $certification, &$removed): void {
            // 認可が回答から親質問を取得する問い合わせ(ルートの解決とは条件の書き方が異なる)
            if ($removed || ! str_contains($query->sql, 'where `qa_threads`.`id` = ?')) {
                return;
            }

            $removed = true;
            QaThread::query()->whereKey($reply->qa_thread_id)->delete();
            app(DestroyCertification::class)($certification->fresh());
        });

        $this->actingAs($reply->user)->{$method}($url, ['body' => 'x'])
            ->assertNotFound()
            ->assertSee('ページが見つかりません')
            ->assertSee('お探しのページは存在しないか、移動した可能性があります。')
            ->assertSee('ダッシュボードへ戻る')
            ->assertDontSee('No query results')
            ->assertSessionMissing('success');

        $this->assertTrue($removed, '親質問の取得後に削除を差し込めていません。');
        $this->assertDatabaseMissing('qa_threads', ['id' => $reply->qa_thread_id]);
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
        $this->assertDatabaseMissing('certifications', ['id' => $certification->id]);
    }

    public function test_removed_reply_is_not_found(): void
    {
        foreach (['update' => 'patch', 'delete' => 'delete'] as $ability => $method) {
            [$reply, $url] = $this->prepare($ability);
            $this->afterAuthorizing($ability, fn () => QaReply::query()->whereKey($reply->id)->delete());

            $this->{$method}($url, ['body' => 'x'])->assertNotFound()->assertSessionMissing('success');
        }
    }

    /**
     * 投稿では対象の回答を作らず、更新と削除では操作者本人の回答を用意する。
     *
     * @return array{QaReply, string}
     */
    private function prepare(string $ability, bool $coach = false): array
    {
        $thread = QaThread::factory()->create();
        $actor = $coach ? $this->assignedCoach($thread) : User::factory()->student()->create();
        $this->actingAs($actor);

        if ($ability === 'create') {
            return [
                QaReply::factory()->for($thread, 'thread')->for($actor)->make()->setRelation('thread', $thread),
                route('qa-board.replies.store', $thread),
            ];
        }

        $reply = $this->replyBy($actor, $thread);
        $name = $ability === 'update' ? 'qa-board.replies.update' : 'qa-board.replies.destroy';

        return [$reply, route($name, $this->params($reply))];
    }

    private function assertBlocked(string $method, string $url, QaReply $reply, string $message): void
    {
        $before = QaReply::query()->get()->toArray();

        $this->{$method}($url, ['body' => '公開されない本文'])
            ->assertRedirect(route('qa-board.index'))
            ->assertSessionMissing('success');

        $this->get(route('qa-board.index'))->assertOk()->assertSee($message)->assertDontSee('公開されない本文');
        $this->assertSame($before, QaReply::query()->get()->toArray());
    }

    private function afterAuthorizing(string $ability, Closure $change): void
    {
        $done = false;
        Gate::after(function (User $user, string $checked) use ($ability, $change, &$done): void {
            if (! $done && $checked === $ability) {
                $done = true;
                $change();
            }
        });
    }
}
