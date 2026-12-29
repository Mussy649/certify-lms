<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreTest extends TestCase
{
    use QaReplyTestHelpers;
    use RefreshDatabase;

    public function test_students_the_author_and_the_assigned_coach_can_reply(): void
    {
        $thread = QaThread::factory()->create();
        $users = [User::factory()->student()->create(), $thread->user, $this->assignedCoach($thread)];

        foreach ($users as $user) {
            $this->actingAs($user)->post(route('qa-board.replies.store', $thread), ['body' => '回答です。'])
                ->assertRedirect(route('qa-board.show', $thread))
                ->assertSessionHas('success', '回答を投稿しました。');
            $this->assertDatabaseHas('qa_replies', ['qa_thread_id' => $thread->id, 'user_id' => $user->id]);
        }

        $this->get(route('qa-board.show', $thread))->assertOk()->assertSee('回答を投稿しました。');
        $this->assertDatabaseCount('qa_replies', 3);
    }

    public function test_server_sets_owner_and_parent_and_keeps_the_thread_state(): void
    {
        $student = User::factory()->student()->create();
        $thread = QaThread::factory()->resolved()->create();
        $other = QaThread::factory()->create();
        $before = $thread->fresh()->getAttributes();

        $this->travel(1)->hour();
        $this->actingAs($student)->post(route('qa-board.replies.store', $thread), [
            'body' => '追加の回答',
            'id' => '01hzzzzzzzzzzzzzzzzzzzzzzz',
            'user_id' => $other->user_id,
            'qa_thread_id' => $other->id,
            'certification_id' => $other->certification_id,
            'status' => 'unresolved',
            'resolved_at' => null,
            'created_at' => '2000-01-01 00:00:00',
            'updated_at' => '2000-01-01 00:00:00',
        ])->assertSessionHas('success');

        $reply = QaReply::sole();
        $this->assertNotSame('01hzzzzzzzzzzzzzzzzzzzzzzz', $reply->id);
        $this->assertSame([$student->id, $thread->id], [$reply->user_id, $reply->qa_thread_id]);
        $this->assertGreaterThan(2000, $reply->created_at->year);
        $this->assertSame($before, $thread->fresh()->getAttributes());
    }

    public function test_line_endings_are_normalized_before_the_length_limit(): void
    {
        $thread = QaThread::factory()->create();
        $this->actingAs(User::factory()->student()->create())->from(route('qa-board.show', $thread));
        $body = str_repeat('あ', 2000)."\r\n".str_repeat('い', 2999);

        $this->post(route('qa-board.replies.store', $thread), ['body' => $body])->assertSessionHasNoErrors();
        $this->assertSame(str_replace("\r\n", "\n", $body), QaReply::sole()->body);

        $this->post(route('qa-board.replies.store', $thread), ['body' => $body.'う'])
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHasErrors('body')
            ->assertSessionHasInput('body');
        $this->assertDatabaseCount('qa_replies', 1);
    }

    public function test_unpermitted_users_cannot_reply(): void
    {
        $thread = QaThread::factory()->create();
        $unassigned = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->unassigned()->create([
            'certification_id' => $thread->certification_id,
            'user_id' => $unassigned->id,
        ]);
        $users = [
            User::factory()->coach()->create(),
            $unassigned,
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->invited()->create(),
        ];

        foreach ($users as $user) {
            $this->actingAs($user)->post(route('qa-board.replies.store', $thread), ['body' => 'x'])->assertForbidden();
        }

        $this->assertDatabaseCount('qa_replies', 0);
    }

    public function test_unpublished_certification_is_forbidden(): void
    {
        $this->actingAs(User::factory()->student()->create());

        foreach (['draft', 'archived'] as $state) {
            $thread = QaThread::factory()->for(Certification::factory()->{$state}())->create();
            $this->post(route('qa-board.replies.store', $thread), ['body' => 'x'])->assertForbidden();
        }

        $this->assertDatabaseCount('qa_replies', 0);
    }

    public function test_guest_and_missing_thread(): void
    {
        $thread = QaThread::factory()->create();

        $this->post(route('qa-board.replies.store', $thread), ['body' => 'x'])->assertRedirect(route('login'));
        $this->actingAs(User::factory()->student()->create())
            ->post('/qa-board/'.str()->ulid().'/replies', ['body' => 'x'])
            ->assertNotFound();
        $this->assertDatabaseCount('qa_replies', 0);
    }
}
