<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_and_assigned_coach_can_view_thread(): void
    {
        $thread = QaThread::factory()->create();
        $coach = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $thread->certification_id,
            'user_id' => $coach->id,
        ]);

        foreach ([User::factory()->student()->create(), $thread->user, $coach] as $user) {
            $this->actingAs($user)->get(route('qa-board.show', $thread))
                ->assertOk()
                ->assertSee($thread->title)
                ->assertSee($thread->body)
                ->assertSee($thread->certification->name)
                ->assertSee($thread->user->name)
                ->assertSee('まだ回答はありません');
        }
    }

    public function test_direct_access_to_unviewable_thread_is_forbidden(): void
    {
        $draft = QaThread::factory()->for(Certification::factory()->draft())->create();
        $published = QaThread::factory()->create();

        $this->actingAs(User::factory()->student()->create())
            ->get(route('qa-board.show', $draft))->assertForbidden();
        $this->actingAs(User::factory()->coach()->create())
            ->get(route('qa-board.show', $published))->assertForbidden();
        $this->actingAs(User::factory()->student()->graduated()->create())
            ->get(route('qa-board.show', $published))->assertForbidden();
        $this->actingAs($published->user)
            ->get(route('admin.qa-board.show', $published))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('qa-board.show', $published))->assertForbidden();
    }

    public function test_admin_can_view_unpublished_thread_with_replies(): void
    {
        $thread = QaThread::factory()->for(Certification::factory()->archived())->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.qa-board.show', $thread))
            ->assertOk()
            ->assertSee($reply->body);
    }

    public function test_replies_are_ordered_oldest_first_then_by_id(): void
    {
        $thread = QaThread::factory()->create();
        $factory = QaReply::factory()->for($thread, 'thread');
        $newer = $factory->create(['created_at' => now()->subHour()]);
        $sameTime = $factory->count(3)->create(['created_at' => now()->subDay()]);

        $response = $this->actingAs($thread->user)->get(route('qa-board.show', $thread))->assertOk();

        $this->assertSame(
            [...$sameTime->pluck('id')->sort()->values(), $newer->id],
            $response->viewData('thread')->replies->pluck('id')->all(),
        );
    }

    public function test_hides_withdrawn_thread_and_reply_authors(): void
    {
        $thread = QaThread::factory()->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();
        $names = [$thread->user->name, $reply->user->name];
        $thread->user->delete();
        $reply->user->delete();

        $response = $this->actingAs(User::factory()->student()->create())
            ->get(route('qa-board.show', $thread));

        $response->assertOk()->assertSee('不明')->assertSee($reply->body);
        foreach ($names as $name) {
            $response->assertDontSee($name);
        }
    }

    public function test_query_count_does_not_grow_with_replies(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->create();
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $thread->certification_id,
            'user_id' => $coach->id,
        ]);
        $factory = QaReply::factory()->for($thread, 'thread');
        $factory->for($coach)->create();

        $baseline = $this->countQueries($coach, route('qa-board.show', $thread));
        $factory->count(5)->create();
        $factory->count(5)->for($coach)->create();

        $this->assertSame($baseline, $this->countQueries($coach, route('qa-board.show', $thread)));
    }

    public function test_index_query_count_does_not_grow_with_threads(): void
    {
        $student = User::factory()->student()->create();
        QaThread::factory()->create();

        $baseline = $this->countQueries($student, route('qa-board.index'));
        QaThread::factory()->count(10)->create()->each(
            fn (QaThread $thread) => QaReply::factory()->for($thread, 'thread')->create(),
        );

        $this->assertSame($baseline, $this->countQueries($student, route('qa-board.index')));
    }

    /**
     * 読み込み済みリレーションが次の計測に持ち越されないよう、ユーザーは毎回取り直す。
     */
    private function countQueries(User $user, string $url): int
    {
        $this->actingAs($user->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
