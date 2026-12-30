<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DisplayTest extends TestCase
{
    use QaReplyTestHelpers;
    use RefreshDatabase;

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidBodies(): array
    {
        return [
            '配列' => [['不正な値']],
            '入れ子の配列' => [[['不正な値']]],
            'null' => [null],
            '整数' => [123456789],
            '空文字' => [''],
            '5001文字' => [str_repeat('a', 5001)],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_forms_are_redisplayed_after_invalid_body(mixed $body): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $this->actingAs($reply->user);
        $pages = [
            ['post', route('qa-board.replies.store', $reply->thread), route('qa-board.show', $reply->thread)],
            ['patch', route('qa-board.replies.update', $this->params($reply)), route('qa-board.replies.edit', $this->params($reply))],
        ];

        foreach ($pages as [$method, $action, $page]) {
            $this->from($page)->{$method}($action, ['body' => $body])
                ->assertRedirect($page)
                ->assertSessionHasErrors('body');

            $this->get($page)->assertOk()->assertDontSee('不正な値')->assertDontSee('123456789');
        }

        $this->assertDatabaseCount('qa_replies', 1);
        $this->assertSame($reply->body, $reply->fresh()->body);
    }

    public function test_buttons_follow_the_permissions(): void
    {
        $thread = QaThread::factory()->create();
        $reply = $this->replyBy(User::factory()->student()->create(), $thread);
        $edit = route('qa-board.replies.edit', $this->params($reply));
        $store = route('qa-board.replies.store', $thread);

        $this->actingAs($reply->user)->get(route('qa-board.show', $thread))
            ->assertSee($edit)->assertSee('この回答を削除しますか')->assertSee($store);
        $this->actingAs(User::factory()->student()->create())->get(route('qa-board.show', $thread))
            ->assertDontSee($edit)->assertDontSee('この回答を削除しますか')->assertSee($store);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.qa-board.show', $thread))
            ->assertDontSee($edit)->assertDontSee($store)
            ->assertSee('action="'.route('admin.qa-board.replies.destroy', $this->params($reply)).'"', false)
            ->assertSee('この回答を削除しますか')
            ->assertDontSee('action="'.route('qa-board.replies.destroy', $this->params($reply)).'"', false);
    }

    public function test_queries_do_not_grow_with_the_number_of_replies(): void
    {
        foreach (['student', 'coach'] as $role) {
            $thread = QaThread::factory()->create();
            $viewer = $role === 'coach' ? $this->assignedCoach($thread) : User::factory()->student()->create();
            $this->replyBy($viewer, $thread);
            $one = $this->countShowQueries($viewer, $thread);

            foreach (range(1, 10) as $ignored) {
                $this->replyBy($viewer, $thread);
            }
            $own = $this->countShowQueries($viewer, $thread);
            $this->replyBy(User::factory()->student()->create(), $thread);

            $this->assertSame($one, $own, $role);
            $this->assertSame($own, $this->countShowQueries($viewer, $thread), $role);
        }
    }

    private function countShowQueries(User $viewer, QaThread $thread): int
    {
        $this->actingAs($viewer->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('qa-board.show', $thread))->assertOk()->assertSee('回答を投稿');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
