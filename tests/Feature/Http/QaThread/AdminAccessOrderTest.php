<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 管理者専用の掲示板ルートは、対象を検索する前に権限を判定する(403 と 404 の差で存在を推測させない)。
 */
class AdminAccessOrderTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTES = [
        'admin.qa-board.index',
        'admin.qa-board.show',
        'admin.qa-board.destroy',
        'admin.qa-board.replies.destroy',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return ['受講生' => ['student'], 'コーチ' => ['coach']];
    }

    #[DataProvider('roles')]
    public function test_non_admin_is_forbidden_without_searching_the_target(string $role): void
    {
        $thread = QaThread::factory()->for(Certification::factory()->draft())->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        $otherReply = QaReply::factory()->create();
        $removedThread = QaThread::factory()->create();
        $removedThread->delete();
        $removedReply = QaReply::factory()->for($thread, 'thread')->create();
        $removedReply->delete();

        $requests = [['get', route('admin.qa-board.index')]];
        foreach ([$thread->id, $removedThread->id, '01arz3ndektsv4rrffq69g5fav', 'invalid-id'] as $id) {
            $requests[] = ['get', route('admin.qa-board.show', $id)];
            $requests[] = ['delete', route('admin.qa-board.destroy', $id)];
        }
        foreach ([$reply->id, $otherReply->id, $removedReply->id, '01arz3ndektsv4rrffq69g5fav', 'invalid-id'] as $id) {
            $requests[] = ['delete', route('admin.qa-board.replies.destroy', ['thread' => $thread, 'reply' => $id])];
        }
        $requests[] = ['delete', route('admin.qa-board.replies.destroy', ['thread' => 'invalid-id', 'reply' => $reply])];

        $this->actingAs(User::factory()->{$role}()->create());
        $counts = [QaThread::query()->count(), QaReply::query()->count()];
        $searches = [];
        DB::listen(function (QueryExecuted $query) use (&$searches): void {
            if (preg_match('/`qa_(threads|replies)`/', $query->sql) === 1) {
                $searches[] = $query->sql;
            }
        });

        foreach ($requests as [$method, $url]) {
            $this->{$method}($url)->assertForbidden();
            $this->{$method.'Json'}($url)->assertForbidden();
        }

        $this->assertSame([], $searches);
        $this->assertSame($counts, [QaThread::query()->count(), QaReply::query()->count()]);
    }

    public function test_admin_still_gets_not_found(): void
    {
        $thread = QaThread::factory()->create();
        $otherReply = QaReply::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.qa-board.show', $thread))->assertOk();
        $this->get(route('admin.qa-board.show', 'invalid-id'))->assertNotFound();
        $this->delete(route('admin.qa-board.destroy', '01arz3ndektsv4rrffq69g5fav'))->assertNotFound();
        $this->delete(route('admin.qa-board.replies.destroy', ['thread' => $thread, 'reply' => $otherReply]))
            ->assertNotFound();
        $this->assertModelExists($otherReply);
    }

    public function test_guest_is_still_asked_to_log_in_before_the_target_is_searched(): void
    {
        $this->get(route('admin.qa-board.show', 'invalid-id'))->assertRedirect(route('login'));
        $this->getJson(route('admin.qa-board.show', 'invalid-id'))->assertUnauthorized();
    }

    public function test_role_is_checked_before_bindings_only_on_the_admin_board_routes(): void
    {
        foreach (self::ROUTES as $name) {
            $this->assertLessThan($this->position($name, SubstituteBindings::class), $this->position($name, ':admin'), $name);
        }

        foreach (['qa-board.show', 'admin.users.show'] as $name) {
            $this->assertGreaterThan($this->position($name, SubstituteBindings::class), $this->position($name, 'EnsureUserRole:'), $name);
        }
    }

    private function position(string $route, string $needle): int
    {
        $middleware = Route::gatherRouteMiddleware(Route::getRoutes()->getByName($route));
        $matched = array_filter($middleware, fn (string $name) => str_contains($name, $needle));
        $this->assertNotEmpty($matched, "{$route}: {$needle}");

        return array_key_first($matched);
    }
}
