<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class DestroyTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_physically_deletes_a_thread_without_replies(): void
    {
        $thread = QaThread::factory()->create();

        $this->actingAs($thread->user)->delete(route('qa-board.destroy', $thread))
            ->assertRedirect(route('qa-board.index'))
            ->assertSessionHas('success', '質問を削除しました。');

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
    }

    public function test_thread_with_any_reply_cannot_be_deleted(): void
    {
        $others = QaReply::factory()->create();
        $ownThread = QaThread::factory()->create();
        $own = QaReply::factory()->for($ownThread, 'thread')->for($ownThread->user)->create();
        $withdrawn = QaReply::factory()->create();
        $withdrawn->user->delete();

        foreach ([$others, $own, $withdrawn] as $reply) {
            $this->actingAs($reply->thread->user)
                ->delete(route('qa-board.destroy', $reply->thread))
                ->assertForbidden();

            $this->assertModelExists($reply);
            $this->assertModelExists($reply->thread);
        }
    }

    public function test_reply_added_after_the_authorization_check_is_protected(): void
    {
        $thread = QaThread::factory()->create();
        $reply = null;
        Gate::after(function (User $user, string $ability) use ($thread, &$reply): void {
            if ($ability === 'delete') {
                $reply ??= QaReply::factory()->for($thread, 'thread')->create();
            }
        });

        $this->actingAs($thread->user)
            ->from(route('qa-board.show', $thread))
            ->delete(route('qa-board.destroy', $thread))
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('error', '回答が投稿されたため、この質問は削除できません。');

        $this->assertModelExists($thread);
        $this->assertModelExists($reply);
    }

    public function test_others_cannot_delete(): void
    {
        $thread = QaThread::factory()->create();

        foreach ([
            User::factory()->student()->create(),
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
        ] as $user) {
            $this->actingAs($user)->delete(route('qa-board.destroy', $thread))->assertForbidden();
        }

        $this->assertModelExists($thread);
    }

    public function test_owner_cannot_delete_when_graduated_or_certification_is_unpublished(): void
    {
        $graduated = QaThread::factory()->for(User::factory()->student()->graduated())->create();
        $unpublished = QaThread::factory()->for(Certification::factory()->draft())->create();

        foreach ([$graduated, $unpublished] as $thread) {
            $this->actingAs($thread->user)->delete(route('qa-board.destroy', $thread))->assertForbidden();
            $this->assertModelExists($thread);
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $thread = QaThread::factory()->create();

        $this->delete(route('qa-board.destroy', $thread))->assertRedirect(route('login'));
        $this->assertModelExists($thread);
    }
}
