<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResolveTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_resolves_a_thread_without_replies_using_the_server_time(): void
    {
        $this->freezeSecond();
        $thread = QaThread::factory()->create();

        $this->actingAs($thread->user)
            ->post(route('qa-board.resolve', $thread), ['resolved_at' => '2000-01-01', 'status' => 'broken'])
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('success', '質問を解決済みにしました。');

        $thread->refresh();
        $this->assertSame(QaThreadStatus::Resolved, $thread->status);
        $this->assertTrue($thread->resolved_at->equalTo(now()));
        $this->get(route('qa-board.show', $thread))->assertSee('未解決に戻す')->assertDontSee('解決済にする');
    }

    public function test_owner_reopens_a_resolved_thread(): void
    {
        $thread = QaThread::factory()->resolved()->create();

        $this->actingAs($thread->user)->post(route('qa-board.unresolve', $thread))
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('success', '質問を未解決に戻しました。');

        $thread->refresh();
        $this->assertSame(QaThreadStatus::Open, $thread->status);
        $this->assertNull($thread->resolved_at);
    }

    public function test_repeated_request_does_not_overwrite_or_toggle_the_state(): void
    {
        $resolved = QaThread::factory()->resolved()->create(['resolved_at' => now()->subDay()->startOfSecond()]);
        $open = QaThread::factory()->create();

        $this->actingAs($resolved->user)->from(route('qa-board.show', $resolved))
            ->post(route('qa-board.resolve', $resolved))
            ->assertRedirect(route('qa-board.show', $resolved))
            ->assertSessionHas('error', 'この質問はすでに解決済みです。');
        $this->postJson(route('qa-board.resolve', $resolved))->assertStatus(409);

        $this->actingAs($open->user)->from(route('qa-board.show', $open))
            ->post(route('qa-board.unresolve', $open))
            ->assertSessionHas('error', 'この質問はすでに未解決です。');

        $this->assertTrue($resolved->resolved_at->equalTo($resolved->fresh()->resolved_at));
        $this->assertSame(QaThreadStatus::Open, $open->fresh()->status);
    }

    public function test_others_cannot_change_the_state(): void
    {
        $open = QaThread::factory()->create();
        $resolved = QaThread::factory()->resolved()->create();

        foreach ([
            User::factory()->student()->create(),
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
        ] as $user) {
            $this->actingAs($user);
            $this->post(route('qa-board.resolve', $open))->assertForbidden();
            $this->post(route('qa-board.unresolve', $resolved))->assertForbidden();
        }

        $this->assertSame(QaThreadStatus::Open, $open->fresh()->status);
        $this->assertSame(QaThreadStatus::Resolved, $resolved->fresh()->status);
    }

    public function test_owner_cannot_change_the_state_on_an_unpublished_certification(): void
    {
        $thread = QaThread::factory()->for(Certification::factory()->archived())->create();

        $this->actingAs($thread->user)->post(route('qa-board.resolve', $thread))->assertForbidden();
        $this->assertSame(QaThreadStatus::Open, $thread->fresh()->status);
    }

    public function test_operation_buttons_do_not_add_queries_per_reply(): void
    {
        $thread = QaThread::factory()->create();
        QaReply::factory()->for($thread, 'thread')->create();
        $one = $this->countShowQueries($thread);

        QaReply::factory()->count(10)->for($thread, 'thread')->create();

        $this->assertSame($one, $this->countShowQueries($thread));
    }

    private function countShowQueries(QaThread $thread): int
    {
        $this->actingAs($thread->user->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('qa-board.show', $thread))->assertOk()->assertSee('編集');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
