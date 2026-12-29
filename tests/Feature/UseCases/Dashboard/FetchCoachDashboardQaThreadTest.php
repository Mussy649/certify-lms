<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\UseCases\Dashboard\FetchCoachDashboardAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FetchCoachDashboardQaThreadTest extends TestCase
{
    use RefreshDatabase;

    public function test_counts_and_lists_only_unanswered_threads_of_assigned_published_certifications(): void
    {
        $coach = User::factory()->coach()->create();
        $certification = $this->assignedCertification($coach, 'published');
        $factory = QaThread::factory()->for($certification);
        $unanswered = $factory->create();
        $factory->resolved()->create();
        QaReply::factory()->for($factory->create(), 'thread')->create();
        QaThread::factory()->for($this->assignedCertification($coach, 'draft'))->create();
        QaThread::factory()->for($this->assignedCertification($coach, 'archived'))->create();
        $removed = QaThread::factory()->create();
        CertificationCoachAssignment::factory()->unassigned()->create([
            'certification_id' => $removed->certification_id,
            'user_id' => $coach->id,
        ]);
        QaThread::factory()->create();

        $viewModel = app(FetchCoachDashboardAction::class)($coach);

        $this->assertSame(1, $viewModel->unansweredQaCount);
        $this->assertSame([$unanswered->id], $viewModel->recentQaThreads->pluck('id')->all());
    }

    public function test_lists_newest_five_threads(): void
    {
        $coach = User::factory()->coach()->create();
        $factory = QaThread::factory()->for($this->assignedCertification($coach, 'published'));
        $threads = collect(range(1, 6))->map(
            fn (int $hours) => $factory->create(['created_at' => now()->subHours($hours)]),
        );

        $viewModel = app(FetchCoachDashboardAction::class)($coach);

        $this->assertSame(6, $viewModel->unansweredQaCount);
        $this->assertSame($threads->take(5)->pluck('id')->all(), $viewModel->recentQaThreads->pluck('id')->all());
    }

    public function test_dashboard_renders_thread_of_withdrawn_author_without_personal_data(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->for($this->assignedCertification($coach, 'published'))->create();
        $name = $thread->user->name;
        $thread->user->delete();

        $this->actingAs($coach)->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee($thread->title)
            ->assertSee('不明')
            ->assertDontSee($name);
    }

    private function assignedCertification(User $coach, string $state): Certification
    {
        $certification = Certification::factory()->{$state}()->create();
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
        ]);

        return $certification;
    }
}
