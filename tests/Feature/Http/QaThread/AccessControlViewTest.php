<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaThread;

use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 掲示板メニューの表示制御と、掲示板の 403 画面に情報が漏れないことを検証する。
 */
class AccessControlViewTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('menuVisibility')]
    public function test_menu_visibility(string $role, string $status, bool $visible): void
    {
        $user = User::factory()->{$role}()->{$status}()->create();

        $response = $this->actingAs($user)->get(route('dashboard.index'))->assertOk();

        $link = 'href="'.route('qa-board.index').'"';
        $visible ? $response->assertSee($link, false) : $response->assertDontSee($link, false);
    }

    public static function menuVisibility(): array
    {
        return [
            'in progress student' => ['student', 'inProgress', true],
            'in progress coach' => ['coach', 'inProgress', true],
            'graduated student' => ['student', 'graduated', false],
            'graduated coach' => ['coach', 'graduated', false],
            'invited student' => ['student', 'invited', false],
            'invited coach' => ['coach', 'invited', false],
        ];
    }

    public function test_admin_menu_is_kept(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('href="'.route('admin.qa-board.index').'"', false);
    }

    public function test_graduated_coach_dashboard_has_no_question_panel_and_runs_no_board_query(): void
    {
        $coach = User::factory()->coach()->graduated()->create();
        DB::enableQueryLog();

        $response = $this->actingAs($coach)->get(route('dashboard.index'))->assertOk();

        $response->assertDontSee('未回答 質問');
        $queries = array_column(DB::getQueryLog(), 'query');
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'qa_'))));
    }

    public function test_graduated_student_index_is_forbidden_in_japanese(): void
    {
        $this->assertForbiddenWithoutLeak(
            User::factory()->student()->graduated()->create(),
            route('qa-board.index'),
            QaThread::factory()->create(),
        );
    }

    #[DataProvider('forbiddenThreads')]
    public function test_forbidden_thread_is_shown_in_japanese_without_leak(string $role, string $status, string $certificationState): void
    {
        $thread = QaThread::factory()
            ->for(Certification::factory()->{$certificationState}()->create(['name' => '秘匿対象の資格']))
            ->create(['title' => '秘匿対象のタイトル', 'body' => '秘匿対象の本文']);

        $this->assertForbiddenWithoutLeak(
            User::factory()->{$role}()->{$status}()->create(),
            route('qa-board.show', $thread),
            $thread,
        );
    }

    public static function forbiddenThreads(): array
    {
        return [
            'graduated coach' => ['coach', 'graduated', 'published'],
            'unassigned coach' => ['coach', 'inProgress', 'published'],
            'unpublished certification' => ['student', 'inProgress', 'draft'],
        ];
    }

    private function assertForbiddenWithoutLeak(User $user, string $url, QaThread $thread): TestResponse
    {
        $response = $this->actingAs($user)->get($url)
            ->assertForbidden()
            ->assertSee('このページを表示する権限がありません。')
            ->assertDontSee('This action is unauthorized.');

        foreach ([$thread->title, $thread->body, $thread->certification->name, $thread->user->name] as $secret) {
            $response->assertDontSee($secret);
        }

        return $response;
    }
}
