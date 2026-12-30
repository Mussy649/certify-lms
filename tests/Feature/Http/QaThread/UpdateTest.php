<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_the_edit_form_with_current_values(): void
    {
        $thread = QaThread::factory()->create();

        $this->actingAs($thread->user)->get(route('qa-board.edit', $thread))
            ->assertOk()
            ->assertSee($thread->title)
            ->assertSee($thread->body)
            ->assertSee(route('qa-board.update', $thread));
    }

    public function test_owner_updates_only_title_and_body_of_a_resolved_thread_with_replies(): void
    {
        $thread = QaThread::factory()->resolved()->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        $before = $thread->fresh();
        $replyBefore = $reply->fresh()->getAttributes();

        $this->actingAs($thread->user)->patch(route('qa-board.update', $thread), [
            'title' => '新しいタイトル',
            'body' => "1行目\r\n2行目",
            'certification_id' => Certification::factory()->published()->create()->id,
            'user_id' => User::factory()->student()->create()->id,
            'status' => QaThreadStatus::Open->value,
            'resolved_at' => null,
        ])
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('success', '質問を更新しました。');

        $after = $thread->fresh();
        $this->assertSame('新しいタイトル', $after->title);
        $this->assertSame("1行目\n2行目", $after->body);
        $this->assertSame($before->certification_id, $after->certification_id);
        $this->assertSame($before->user_id, $after->user_id);
        $this->assertSame(QaThreadStatus::Resolved, $after->status);
        $this->assertTrue($before->resolved_at->equalTo($after->resolved_at));
        $this->assertSame($replyBefore, $reply->fresh()->getAttributes());
    }

    public function test_invalid_input_keeps_the_stored_thread_and_old_values(): void
    {
        $thread = QaThread::factory()->create(['title' => '元のタイトル']);

        $this->actingAs($thread->user)
            ->from(route('qa-board.edit', $thread))
            ->patch(route('qa-board.update', $thread), ['title' => '', 'body' => '入力中の本文'])
            ->assertRedirect(route('qa-board.edit', $thread))
            ->assertSessionHasErrors('title')
            ->assertSessionHasInput('body', '入力中の本文');

        $message = session('errors')->first('title');
        $this->assertSame(trans('validation.required', ['attribute' => 'タイトル']), $message);
        $this->assertMatchesRegularExpression('/[ぁ-ん]/u', $message);

        $this->assertSame('元のタイトル', $thread->fresh()->title);
    }

    public function test_others_cannot_edit_or_update(): void
    {
        $thread = QaThread::factory()->create(['title' => '元のタイトル']);
        $users = [
            User::factory()->student()->create(),
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
        ];
        $thread->certification->coaches()->attach($users[1], [
            'id' => (string) str()->ulid(),
            'assigned_by_user_id' => $users[2]->id,
            'assigned_at' => now(),
        ]);

        foreach ($users as $user) {
            $this->actingAs($user);
            $this->get(route('qa-board.edit', $thread))->assertForbidden();
            $this->patch(route('qa-board.update', $thread), ['title' => 'x', 'body' => 'x'])->assertForbidden();
        }

        $this->assertSame('元のタイトル', $thread->fresh()->title);
    }

    public function test_owner_cannot_edit_when_graduated_or_certification_is_unpublished(): void
    {
        $graduated = QaThread::factory()->for(User::factory()->student()->graduated())->create();
        $unpublished = QaThread::factory()->for(Certification::factory()->archived())->create();

        foreach ([$graduated, $unpublished] as $thread) {
            $this->actingAs($thread->user);
            $this->get(route('qa-board.edit', $thread))->assertForbidden();
            $this->patch(route('qa-board.update', $thread), ['title' => 'x', 'body' => 'x'])->assertForbidden();
        }
    }

    public function test_missing_thread_is_not_found(): void
    {
        $this->actingAs(User::factory()->student()->create());
        $url = '/qa-board/'.str()->ulid();

        $this->get($url.'/edit')->assertNotFound();
        $this->patch($url)->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->post($url.'/resolve')->assertNotFound();
        $this->post($url.'/unresolve')->assertNotFound();
    }
}
