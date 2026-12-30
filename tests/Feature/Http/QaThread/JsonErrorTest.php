<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 掲示板の JSON の 403 / 404 は日本語の見出しだけを返し、内部情報を含めない。
 */
class JsonErrorTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN = ['message' => 'アクセス権限がありません'];

    private const NOT_FOUND = ['message' => 'ページが見つかりません'];

    /**
     * @return array<string, array{bool}>
     */
    public static function debugModes(): array
    {
        return ['debug 無効' => [false], 'debug 有効' => [true]];
    }

    #[DataProvider('debugModes')]
    public function test_forbidden_responses(bool $debug): void
    {
        config(['app.debug' => $debug]);
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        $this->actingAs(User::factory()->student()->create());

        // Policy、FormRequest、role Middleware のそれぞれが拒否する経路
        $this->assertBody(403, self::FORBIDDEN, $this->deleteJson(route('qa-board.destroy', $thread)));
        $this->assertBody(403, self::FORBIDDEN, $this->patchJson(route('qa-board.replies.update', [$thread, $reply]), ['body' => 'x']));
        $this->assertBody(403, self::FORBIDDEN, $this->deleteJson(route('admin.qa-board.destroy', $thread)));
        $this->actingAs(User::factory()->admin()->create());
        $this->assertBody(403, self::FORBIDDEN, $this->getJson(route('qa-board.index')));
    }

    #[DataProvider('debugModes')]
    public function test_not_found_responses_from_route_model_binding(bool $debug): void
    {
        config(['app.debug' => $debug]);
        $thread = QaThread::factory()->create();
        $otherReply = QaReply::factory()->create();

        $this->actingAs(User::factory()->student()->create());
        $this->assertBody(404, self::NOT_FOUND, $this->getJson(route('qa-board.show', 'invalid-id')));
        $this->assertBody(404, self::NOT_FOUND, $this->deleteJson(route('qa-board.replies.destroy', [$thread, $otherReply])));

        $this->actingAs(User::factory()->admin()->create());
        $this->assertBody(404, self::NOT_FOUND, $this->getJson(route('admin.qa-board.show', 'invalid-id')));
        $this->assertBody(404, self::NOT_FOUND, $this->deleteJson(route('admin.qa-board.replies.destroy', [$thread, $otherReply])));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function deletions(): array
    {
        return ['本人' => ['student', 'qa-board.destroy'], '管理者' => ['admin', 'admin.qa-board.destroy']];
    }

    #[DataProvider('deletions')]
    public function test_not_found_when_the_target_disappears_inside_the_action(string $role, string $route): void
    {
        config(['app.debug' => false]);
        $thread = QaThread::factory()->create();
        Gate::after(function (User $user, string $ability) use ($thread): void {
            if ($ability === 'delete') {
                QaThread::query()->whereKey($thread->id)->delete();
            }
        });

        $this->actingAs($role === 'admin' ? User::factory()->admin()->create() : $thread->user);

        $this->assertBody(404, self::NOT_FOUND, $this->deleteJson(route($route, $thread)));
    }

    public function test_authentication_conflict_and_validation_errors_are_unchanged(): void
    {
        config(['app.debug' => false]);
        $thread = QaThread::factory()->resolved()->create();

        $this->getJson(route('admin.qa-board.index'))->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
        $this->actingAs($thread->user);
        $this->postJson(route('qa-board.resolve', $thread))
            ->assertStatus(409)->assertExactJson(['message' => 'この質問はすでに解決済みです。']);
        $this->patchJson(route('qa-board.update', $thread), [])
            ->assertStatus(422)->assertJsonValidationErrors(['title', 'body']);
    }

    public function test_html_error_pages_are_unchanged(): void
    {
        config(['app.debug' => false]);
        $this->actingAs(User::factory()->student()->create());
        $this->get(route('admin.qa-board.show', 'invalid-id'))->assertForbidden()
            ->assertSee('アクセス権限がありません')->assertSee('このページを表示する権限がありません。')->assertSee('ダッシュボードへ戻る');
        $this->get(route('qa-board.show', 'invalid-id'))->assertNotFound()
            ->assertSee('ページが見つかりません')->assertSee('お探しのページは存在しないか、移動した可能性があります。')->assertSee('ダッシュボードへ戻る');
    }

    public function test_other_json_errors_are_unchanged(): void
    {
        config(['app.debug' => false]);
        $certification = Certification::factory()->create();
        $this->actingAs(User::factory()->student()->create());
        $this->deleteJson(route('admin.certifications.destroy', $certification))
            ->assertForbidden()->assertExactJson(['message' => '']);

        $this->actingAs(User::factory()->admin()->create());
        $this->deleteJson(route('admin.certifications.destroy', 'invalid-id'))
            ->assertNotFound()->assertExactJson(['message' => 'No query results for model [App\\Models\\Certification] invalid-id']);
        $this->getJson('/api/undefined-path')
            ->assertNotFound()->assertJsonPath('error_code', 'NOT_FOUND')->assertJsonPath('message', '指定されたリソースが見つかりません。');
    }

    /**
     * @param array{message: string} $body
     */
    private function assertBody(int $status, array $body, TestResponse $response): void
    {
        $response->assertStatus($status)->assertExactJson($body);
    }
}
