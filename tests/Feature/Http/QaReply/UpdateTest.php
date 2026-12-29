<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateTest extends TestCase
{
    use QaReplyTestHelpers;
    use RefreshDatabase;

    public function test_owner_edits_only_the_body_even_on_a_resolved_thread(): void
    {
        $thread = QaThread::factory()->resolved()->create();
        $coach = $this->assignedCoach($thread);

        foreach ([User::factory()->student()->create(), $coach] as $author) {
            $reply = $this->replyBy($author, $thread);
            $other = QaThread::factory()->create();
            $threadBefore = $thread->fresh()->getAttributes();

            $this->actingAs($author)->get(route('qa-board.replies.edit', $this->params($reply)))
                ->assertOk()
                ->assertSee($reply->body)
                ->assertSee(route('qa-board.replies.update', $this->params($reply)));

            $this->travel(1)->minute();
            $this->patch(route('qa-board.replies.update', $this->params($reply)), [
                'body' => "1行目\r\n2行目",
                'user_id' => $other->user_id,
                'qa_thread_id' => $other->id,
                'created_at' => '2000-01-01 00:00:00',
            ])
                ->assertRedirect(route('qa-board.show', $thread))
                ->assertSessionHas('success', '回答を更新しました。');

            $after = $reply->fresh();
            $this->assertSame("1行目\n2行目", $after->body);
            $this->assertSame([$author->id, $thread->id], [$after->user_id, $after->qa_thread_id]);
            $this->assertTrue($reply->fresh()->created_at->equalTo($reply->created_at));
            $this->assertSame($threadBefore, $thread->fresh()->getAttributes());
        }
    }

    public function test_invalid_input_keeps_the_stored_body_and_the_typed_text(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $url = route('qa-board.replies.edit', $this->params($reply));
        $body = str_repeat('あ', 5001);

        $this->actingAs($reply->user)->from($url)
            ->patch(route('qa-board.replies.update', $this->params($reply)), ['body' => $body])
            ->assertRedirect($url)
            ->assertSessionHasErrors('body')
            ->assertSessionHasInput('body', $body);

        $this->assertSame($reply->body, $reply->fresh()->body);
    }

    public function test_others_cannot_edit_or_update(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());

        foreach ([
            User::factory()->student()->create(),
            $reply->thread->user,
            $this->assignedCoach($reply->thread),
            User::factory()->admin()->create(),
        ] as $user) {
            $this->actingAs($user);
            $this->get(route('qa-board.replies.edit', $this->params($reply)))->assertForbidden();
            $this->patch(route('qa-board.replies.update', $this->params($reply)), ['body' => 'x'])->assertForbidden();
        }

        $this->assertSame($reply->body, $reply->fresh()->body);
    }

    public function test_owner_loses_access_when_unassigned_unpublished_or_graduated(): void
    {
        $thread = QaThread::factory()->create();
        $coach = $this->assignedCoach($thread);
        $unassigned = $this->replyBy($coach, $thread);
        CertificationCoachAssignment::query()->where('user_id', $coach->id)->update(['unassigned_at' => now()]);

        $unpublished = $this->replyBy(
            User::factory()->student()->create(),
            QaThread::factory()->for(Certification::factory()->archived())->create(),
        );
        $graduated = $this->replyBy(User::factory()->student()->graduated()->create());

        foreach ([$unassigned, $unpublished, $graduated] as $reply) {
            $this->actingAs($reply->user);
            $this->get(route('qa-board.replies.edit', $this->params($reply)))->assertForbidden();
            $this->patch(route('qa-board.replies.update', $this->params($reply)), ['body' => 'x'])->assertForbidden();
            $this->delete(route('qa-board.replies.destroy', $this->params($reply)))->assertForbidden();
            $this->assertSame($reply->body, $reply->fresh()->body);
        }
    }

    public function test_reply_of_another_thread_or_unknown_ids_are_not_found(): void
    {
        $reply = $this->replyBy(User::factory()->student()->create());
        $anotherThread = QaThread::factory()->create();
        $this->actingAs($reply->user);
        $unknown = (string) str()->ulid();

        foreach ([
            "/qa-board/{$anotherThread->id}/replies/{$reply->id}",
            "/qa-board/{$unknown}/replies/{$reply->id}",
            "/qa-board/{$reply->qa_thread_id}/replies/{$unknown}",
            "/qa-board/{$reply->qa_thread_id}/replies/not-a-ulid",
        ] as $url) {
            $this->get($url.'/edit')->assertNotFound();
            $this->patch($url, ['body' => 'x'])->assertNotFound();
            $this->delete($url)->assertNotFound();
        }

        $this->assertSame($reply->body, $reply->fresh()->body);
    }
}
