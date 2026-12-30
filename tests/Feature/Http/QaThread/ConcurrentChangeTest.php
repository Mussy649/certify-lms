<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 認可や入力検証の後にデータが変化した場合の挙動。処理の途中に変更を差し込んで順序を再現する(接続は 1 本)。
 */
class ConcurrentChangeTest extends TestCase
{
    use RefreshDatabase;

    private const UNAVAILABLE_FOR_POST = 'この資格は現在公開されていないため、質問を投稿できません。';

    private const UNAVAILABLE_FOR_OPERATION = 'この資格は現在公開されていないため、質問を操作できません。';

    public function test_post_keeps_the_input_when_the_certification_becomes_unavailable(): void
    {
        $this->actingAs(User::factory()->student()->create());
        $certification = Certification::factory()->published()->create();
        $this->unpublishAfterValidation($certification);

        $this->post(route('qa-board.store'), $this->payload($certification))
            ->assertRedirect(route('qa-board.create'))
            ->assertSessionHas('error', self::UNAVAILABLE_FOR_POST)
            ->assertSessionHasInput('title', '入力中のタイトル')
            ->assertSessionHasInput('body', "1行目\n2行目");
        $this->assertNull(session()->getOldInput('certification_id'));

        $response = $this->get(route('qa-board.create'))
            ->assertOk()
            ->assertSee(self::UNAVAILABLE_FOR_POST)
            ->assertSee('入力中のタイトル')
            ->assertSee("1行目\n2行目", false)
            ->assertDontSee($certification->id);
        $this->assertTrue($response->viewData('certifications')->isEmpty());

        $another = Certification::factory()->published()->create();
        $this->post(route('qa-board.store'), $this->payload($another))
            ->assertSessionHas('success');
        $this->assertSame($another->id, QaThread::sole()->certification_id);
    }

    public function test_post_returns_json_conflict_when_the_certification_is_deleted(): void
    {
        $this->actingAs(User::factory()->student()->create());
        $certification = Certification::factory()->published()->create();
        $this->unpublishAfterValidation($certification, delete: true);

        $this->postJson(route('qa-board.store'), $this->payload($certification))
            ->assertStatus(409)
            ->assertJsonPath('message', self::UNAVAILABLE_FOR_POST);

        $this->assertDatabaseCount('qa_threads', 0);
    }

    public function test_unavailable_selection_returns_to_the_placeholder_after_validation_error(): void
    {
        $this->actingAs(User::factory()->student()->create());
        Certification::factory()->published()->create();
        $draft = Certification::factory()->draft()->create();

        $this->from(route('qa-board.create'))->post(route('qa-board.store'), $this->payload($draft))
            ->assertSessionHasErrors('certification_id');

        $this->assertMatchesRegularExpression(
            '/<option value="" disabled\s+selected/',
            $this->get(route('qa-board.create'))->assertOk()->getContent(),
        );
    }

    /**
     * @return array<string, array{string, string, array<string, string>, string}>
     */
    public static function operations(): array
    {
        return [
            '更新' => ['update', 'patch', ['title' => '変更後', 'body' => '変更後'], 'qa-board.update'],
            '削除' => ['delete', 'delete', [], 'qa-board.destroy'],
            '解決' => ['resolve', 'post', [], 'qa-board.resolve'],
            '未解決に戻す' => ['unresolve', 'post', [], 'qa-board.unresolve'],
        ];
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('operations')]
    public function test_thread_removed_after_authorization_is_not_found(string $ability, string $method, array $data, string $route): void
    {
        $thread = $this->threadFor($ability);
        $this->afterAuthorizing($ability, fn () => QaThread::query()->whereKey($thread->id)->delete());

        $this->actingAs($thread->user)->{$method}(route($route, $thread), $data)
            ->assertNotFound()
            ->assertSessionMissing('success');
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('operations')]
    public function test_certification_unpublished_after_authorization_blocks_the_write(string $ability, string $method, array $data, string $route): void
    {
        $thread = $this->threadFor($ability);
        $before = $thread->fresh()->getAttributes();
        $this->afterAuthorizing($ability, fn () => Certification::query()
            ->whereKey($thread->certification_id)
            ->update(['status' => CertificationStatus::Draft->value]));

        $this->actingAs($thread->user)->{$method.'Json'}(route($route, $thread), $data)
            ->assertStatus(409)
            ->assertJsonPath('message', self::UNAVAILABLE_FOR_OPERATION);

        $this->assertSame($before, $thread->fresh()->getAttributes());
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('operations')]
    public function test_html_request_returns_to_the_list_when_the_certification_is_unpublished(string $ability, string $method, array $data, string $route): void
    {
        $thread = $this->threadFor($ability);
        $reply = $ability === 'delete' ? null : QaReply::factory()->for($thread, 'thread')->create();
        $before = [$thread->fresh()->getAttributes(), $reply?->fresh()->getAttributes()];
        $this->afterAuthorizing($ability, fn () => Certification::query()
            ->whereKey($thread->certification_id)
            ->update(['status' => CertificationStatus::Draft->value]));

        $response = $this->actingAs($thread->user)
            ->from(route($ability === 'update' ? 'qa-board.edit' : 'qa-board.show', $thread))
            ->{$method}(route($route, $thread), $data)
            ->assertRedirect()
            ->assertSessionMissing('success');

        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee(self::UNAVAILABLE_FOR_OPERATION)
            ->assertDontSee($thread->title);
        $response->assertRedirect(route('qa-board.index'));
        $this->assertSame($before, [$thread->fresh()->getAttributes(), $reply?->fresh()->getAttributes()]);
    }

    public function test_state_changed_after_authorization_is_a_conflict(): void
    {
        $thread = QaThread::factory()->create();
        $resolvedAt = now()->subDay()->startOfSecond();
        $this->afterAuthorizing('resolve', fn () => QaThread::query()->whereKey($thread->id)->update([
            'status' => QaThreadStatus::Resolved->value,
            'resolved_at' => $resolvedAt,
        ]));

        $this->actingAs($thread->user)->postJson(route('qa-board.resolve', $thread))
            ->assertStatus(409)
            ->assertJsonPath('message', 'この質問はすでに解決済みです。');

        $this->assertTrue($resolvedAt->equalTo($thread->fresh()->resolved_at));
    }

    public function test_reply_added_after_authorization_is_a_json_conflict(): void
    {
        $thread = QaThread::factory()->create();
        $this->afterAuthorizing('delete', fn () => QaReply::factory()->for($thread, 'thread')->create());

        $this->actingAs($thread->user)->deleteJson(route('qa-board.destroy', $thread))
            ->assertStatus(409)
            ->assertJsonPath('message', '回答が投稿されたため、この質問は削除できません。');

        $this->assertModelExists($thread);
        $this->assertDatabaseCount('qa_replies', 1);
    }

    private function threadFor(string $ability): QaThread
    {
        $factory = QaThread::factory();

        return $ability === 'unresolve' ? $factory->resolved()->create() : $factory->create();
    }

    /**
     * 指定の認可が最初に通った直後に、一度だけ変更を加える。
     */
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

    private function unpublishAfterValidation(Certification $certification, bool $delete = false): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use ($certification, $delete, &$done): void {
            if ($done || ! str_contains($query->sql, 'count(*) as aggregate from `certifications`')) {
                return;
            }

            $done = true;
            $target = Certification::query()->whereKey($certification->id);
            $delete ? $target->delete() : $target->update(['status' => CertificationStatus::Draft->value]);
        });
    }

    /**
     * @return array{certification_id: string, title: string, body: string}
     */
    private function payload(Certification $certification): array
    {
        return ['certification_id' => $certification->id, 'title' => '入力中のタイトル', 'body' => "1行目\r\n2行目"];
    }
}
