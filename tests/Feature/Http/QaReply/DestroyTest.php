<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Models\QaThread;
use App\Models\User;
use App\UseCases\Dashboard\FetchCoachDashboardAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DestroyTest extends TestCase
{
    use QaReplyTestHelpers;
    use RefreshDatabase;

    public function test_owner_deletes_only_the_target_reply(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $other = $this->replyBy(User::factory()->student()->create(), $reply->thread);

        $this->actingAs($reply->user)->delete(route('qa-board.replies.destroy', $this->params($reply)))
            ->assertRedirect(route('qa-board.show', $reply->qa_thread_id))
            ->assertSessionHas('success', '回答を削除しました。');

        $this->assertModelMissing($reply);
        $this->assertModelExists($other);
        $this->assertModelExists($reply->thread);
    }

    public function test_deleting_the_last_reply_returns_the_thread_to_unanswered(): void
    {
        $thread = QaThread::factory()->create();
        $coach = $this->assignedCoach($thread);
        $reply = $this->replyBy($coach, $thread);
        $this->assertFalse($thread->user->can('delete', $thread));
        $this->assertSame(0, app(FetchCoachDashboardAction::class)($coach)->unansweredQaCount);

        $this->actingAs($coach)->delete(route('qa-board.replies.destroy', $this->params($reply)));

        $this->assertTrue($thread->user->can('delete', $thread));
        $this->assertSame(1, app(FetchCoachDashboardAction::class)($coach)->unansweredQaCount);
        $this->actingAs($thread->user)->get(route('qa-board.index'))->assertSee('未回答');
    }

    public function test_resolved_thread_stays_resolved_after_the_last_reply_is_deleted(): void
    {
        $thread = QaThread::factory()->resolved()->create();
        $reply = $this->replyBy(User::factory()->student()->create(), $thread);
        $before = $thread->fresh()->getAttributes();

        $this->actingAs($reply->user)->delete(route('qa-board.replies.destroy', $this->params($reply)));

        $this->assertSame($before, $thread->fresh()->getAttributes());
    }

    public function test_others_cannot_delete(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());

        foreach ([
            User::factory()->student()->create(),
            $reply->thread->user,
            $this->assignedCoach($reply->thread),
            User::factory()->admin()->create(),
        ] as $user) {
            $this->actingAs($user)
                ->delete(route('qa-board.replies.destroy', $this->params($reply)))
                ->assertForbidden();
        }

        $this->assertModelExists($reply);
    }
}
