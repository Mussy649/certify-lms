<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('qa-board.index'))->assertRedirect(route('login'));
        $this->get(route('admin.qa-board.index'))->assertRedirect(route('login'));
    }

    #[DataProvider('forbiddenAccess')]
    public function test_forbidden_access(string $role, string $status, string $route): void
    {
        $user = User::factory()->{$role}()->{$status}()->create();

        $this->actingAs($user)->get(route($route))->assertForbidden();
    }

    public static function forbiddenAccess(): array
    {
        return [
            'admin on general' => ['admin', 'inProgress', 'qa-board.index'],
            'student on admin' => ['student', 'inProgress', 'admin.qa-board.index'],
            'coach on admin' => ['coach', 'inProgress', 'admin.qa-board.index'],
            'graduated student' => ['student', 'graduated', 'qa-board.index'],
            'invited student' => ['student', 'invited', 'qa-board.index'],
            'graduated coach' => ['coach', 'graduated', 'qa-board.index'],
        ];
    }

    public function test_student_sees_only_published_certification_threads_without_enrollment(): void
    {
        $published = QaThread::factory()->create();
        QaThread::factory()->for(Certification::factory()->draft())->create();
        QaThread::factory()->for(Certification::factory()->archived())->create();

        $response = $this->visit(User::factory()->student()->create());

        $this->assertThreadIds([$published->id], $response);
        $response->assertSee($published->title);
        $this->assertSame([$published->certification_id], $response->viewData('certifications')->pluck('id')->all());
    }

    public function test_coach_sees_only_assigned_published_certification_threads(): void
    {
        $coach = User::factory()->coach()->create();
        $assigned = QaThread::factory()->create();
        $draft = QaThread::factory()->for(Certification::factory()->draft())->create();
        $removed = QaThread::factory()->create();
        QaThread::factory()->create();
        $this->assignCoach($coach, $assigned->certification_id);
        $this->assignCoach($coach, $draft->certification_id);
        CertificationCoachAssignment::factory()->unassigned()->create([
            'certification_id' => $removed->certification_id,
            'user_id' => $coach->id,
        ]);

        $response = $this->visit($coach);

        $this->assertThreadIds([$assigned->id], $response);
        $this->assertSame([$assigned->certification_id], $response->viewData('certifications')->pluck('id')->all());
    }

    public function test_admin_sees_all_certification_threads(): void
    {
        $threads = [
            QaThread::factory()->create(),
            QaThread::factory()->for(Certification::factory()->draft())->create(),
            QaThread::factory()->for(Certification::factory()->archived())->create(),
        ];

        $response = $this->visit(User::factory()->admin()->create(), [], 'admin.qa-board.index');

        $this->assertEqualsCanonicalizing(
            array_column($threads, 'id'),
            $response->viewData('threads')->pluck('id')->all(),
        );
        $this->assertCount(3, $response->viewData('certifications'));
        $response->assertSee(route('admin.qa-board.show', $threads[0]));
    }

    public function test_keyword_matches_thread_body_only(): void
    {
        $match = QaThread::factory()->create(['body' => '二分探索の計算量について']);
        QaThread::factory()->create(['title' => '二分探索', 'body' => '別の本文']);
        $other = QaThread::factory()->create(['body' => '別の本文']);
        QaReply::factory()->for($other, 'thread')->create(['body' => '二分探索の回答']);

        $response = $this->visit(User::factory()->student()->create(), ['keyword' => '二分探索']);

        $this->assertThreadIds([$match->id], $response);
    }

    public function test_keyword_treats_like_wildcards_literally(): void
    {
        $match = QaThread::factory()->create(['body' => '正答率 100% の意味']);
        QaThread::factory()->create(['body' => '別の本文']);

        $response = $this->visit(User::factory()->student()->create(), ['keyword' => '%']);

        $this->assertThreadIds([$match->id], $response);
    }

    public function test_combines_filters_and_keeps_them_in_the_form(): void
    {
        $certification = Certification::factory()->published()->create();
        $factory = QaThread::factory()->for($certification);
        $match = $factory->resolved()->create(['body' => 'target body']);
        $factory->create(['body' => 'target body']);
        $factory->resolved()->create(['body' => 'another']);
        QaThread::factory()->resolved()->create(['body' => 'target body']);
        $filters = ['keyword' => 'target', 'certification_id' => $certification->id, 'status' => 'resolved'];

        $response = $this->visit(User::factory()->student()->create(), $filters);

        $this->assertThreadIds([$match->id], $response);
        $response->assertViewHas('filters', $filters);
        $response->assertSee('value="target"', false);
    }

    public function test_filters_unresolved_threads(): void
    {
        $open = QaThread::factory()->create();
        QaThread::factory()->resolved()->create();

        $response = $this->visit(User::factory()->student()->create(), ['status' => 'unresolved']);

        $this->assertThreadIds([$open->id], $response);
    }

    public function test_certification_filter_cannot_bypass_viewable_range(): void
    {
        $draft = QaThread::factory()->for(Certification::factory()->draft())->create();

        $this->actingAs(User::factory()->student()->create())
            ->from(route('qa-board.index'))
            ->get(route('qa-board.index', ['certification_id' => $draft->certification_id]))
            ->assertRedirect(route('qa-board.index'))
            ->assertSessionHasErrors('certification_id');
    }

    public function test_shows_empty_state_when_nothing_matches(): void
    {
        $response = $this->visit(User::factory()->student()->create(), ['keyword' => 'no match']);

        $response->assertSee('該当する質問はまだありません');
    }

    public function test_orders_by_newest_then_id(): void
    {
        $older = QaThread::factory()->create(['created_at' => now()->subDay()]);
        $sameTime = QaThread::factory()->count(3)->create(['created_at' => now()->subHour()]);

        $response = $this->visit(User::factory()->student()->create());

        $this->assertThreadIds([...$sameTime->pluck('id')->sortDesc()->values(), $older->id], $response);
    }

    public function test_paginates_20_per_page_and_keeps_query_string(): void
    {
        QaThread::factory()->count(21)->create(['body' => 'paging target']);
        $student = User::factory()->student()->create();

        $first = $this->visit($student, ['keyword' => 'paging']);
        $second = $this->visit($student, ['keyword' => 'paging', 'page' => 2]);

        $this->assertCount(20, $first->viewData('threads'));
        $this->assertSame(21, $first->viewData('threads')->total());
        $this->assertStringContainsString('keyword=paging', $first->viewData('threads')->url(2));
        $this->assertCount(1, $second->viewData('threads'));
    }

    public function test_shows_reply_count_and_hides_withdrawn_author(): void
    {
        $thread = QaThread::factory()->create();
        QaReply::factory()->count(2)->for($thread, 'thread')->create();
        $name = $thread->user->name;
        $thread->user->delete();

        $response = $this->visit(User::factory()->student()->create());

        $this->assertSame(2, $response->viewData('threads')->first()->replies_count);
        $response->assertSee('不明');
        $response->assertDontSee($name);
    }

    private function visit(User $user, array $query = [], string $route = 'qa-board.index'): TestResponse
    {
        return $this->actingAs($user)->get(route($route, $query))->assertOk();
    }

    private function assertThreadIds(array $expected, TestResponse $response): void
    {
        $this->assertSame($expected, $response->viewData('threads')->pluck('id')->all());
    }

    private function assignCoach(User $coach, string $certificationId): void
    {
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $certificationId,
            'user_id' => $coach->id,
        ]);
    }
}
