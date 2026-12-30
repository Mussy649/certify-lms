<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Database\Seeders\CertificationCategorySeeder;
use Database\Seeders\CertificationSeeder;
use Database\Seeders\QaBoardSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class QaBoardSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([UserSeeder::class, CertificationCategorySeeder::class, CertificationSeeder::class]);
    }

    public function test_covers_public_certifications_and_fixed_accounts_without_enrollment(): void
    {
        $this->seed(QaBoardSeeder::class);

        $student = User::where('email', 'student@certify-lms.test')->firstOrFail();
        $coach = User::where('email', 'coach@certify-lms.test')->firstOrFail();
        $threads = QaThread::visibleTo($student)->withCount('replies')->get();
        $this->assertCount(36, $threads);
        $this->assertEqualsCanonicalizing(Certification::published()->pluck('id')->all(),
            $threads->pluck('certification_id')->unique()->all());
        $this->assertTrue($threads->pluck('created_at')->duplicates()->isNotEmpty());
        $this->assertGreaterThan(1, $threads->pluck('created_at')->unique()->count());

        $own = $threads->where('user_id', $student->id);
        $this->assertTrue($own->contains('replies_count', 0));
        $this->assertTrue($own->contains('replies_count', 1));
        $this->assertTrue($own->contains('status', QaThreadStatus::Resolved));
        $this->assertTrue(QaReply::where('user_id', $student->id)
            ->whereIn('qa_thread_id', $threads->where('user_id', '!=', $student->id)->modelKeys())->exists());

        $assigned = QaThread::visibleTo($coach)->withCount('replies')->get();
        $this->assertLessThan($threads->count(), $assigned->count());
        $open = $assigned->where('status', QaThreadStatus::Open);
        $this->assertGreaterThanOrEqual(6, $open->where('replies_count', 0)->count());
        $this->assertTrue($open->where('replies_count', '>', 0)->isNotEmpty());
        $this->assertTrue($assigned->contains('status', QaThreadStatus::Resolved));
        $this->assertTrue(QaReply::where('user_id', $coach->id)->exists());
        $this->assertDatabaseCount('enrollments', 0);
        $this->assertFalse(Certification::where('status', CertificationStatus::Draft)->has('qaThreads')->exists());
    }

    public function test_authors_history_and_reply_times_are_consistent(): void
    {
        $this->seed(QaBoardSeeder::class);

        $users = User::withTrashed()->get()->keyBy('id');
        $threads = QaThread::with(['certification.coaches', 'replies'])->get();
        $this->assertCount(37, $threads);
        $this->assertDatabaseCount('qa_replies', 32);
        $this->assertTrue($threads->contains(fn ($thread) => $thread->replies->pluck('user_id')->unique()->count() > 1));
        $this->assertTrue($threads->contains(fn ($thread) => $users[$thread->user_id]->trashed()));
        $this->assertTrue(QaReply::whereIn('user_id', $users->filter->trashed()->modelKeys())->exists());
        $this->assertTrue($threads->contains(fn ($thread) => $thread->certification->status === CertificationStatus::Archived));

        $afterResolution = false;
        foreach ($threads as $thread) {
            $author = $users[$thread->user_id];
            $this->assertSame(UserRole::Student, $author->role);
            $this->assertTrue($thread->created_at->lte(now()));
            $this->assertSame($thread->status === QaThreadStatus::Resolved, $thread->resolved_at !== null);
            if ($thread->resolved_at) {
                $this->assertTrue($thread->resolved_at->between($thread->created_at, now()));
            }
            if ($author->trashed()) {
                $this->assertTrue($thread->created_at->lt($author->deleted_at));
            }
            foreach ($thread->replies as $reply) {
                $user = $users[$reply->user_id];
                $this->assertTrue($reply->created_at->between($thread->created_at, now()));
                $this->assertContains($user->role, [UserRole::Coach, UserRole::Student]);
                if ($user->role === UserRole::Coach) {
                    $this->assertTrue($thread->certification->coaches->contains($user));
                }
                if ($user->trashed()) {
                    $this->assertTrue($reply->created_at->lt($user->deleted_at));
                }
                if ($thread->certification->archived_at) {
                    $this->assertTrue($reply->created_at->lt($thread->certification->archived_at));
                }
                if ($thread->resolved_at && $reply->created_at->gt($thread->resolved_at)) {
                    $afterResolution = true;
                }
            }
        }
        $this->assertTrue($afterResolution);
    }

    public function test_reruns_preserve_manual_posts_and_existing_records(): void
    {
        $cert = Certification::published()->firstOrFail();
        $student = User::where('email', 'student@certify-lms.test')->firstOrFail();
        $manual = QaThread::factory()->for($cert)->for($student)->create(['title' => '模試の見直し方']);
        $reply = QaReply::factory()->for($manual, 'thread')->for($student)->create();
        $tables = ['users', 'certifications', 'certification_coach_assignments', 'enrollments'];
        $snapshot = fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson();
        $before = array_map($snapshot, $tables);
        Mail::fake();
        Notification::fake();

        $this->seed(QaBoardSeeder::class);
        $this->assertDatabaseCount('qa_threads', 38);
        $this->assertDatabaseCount('qa_replies', 33);
        $this->assertSame($manual->getRawOriginal('title'), $manual->fresh()->title);
        $this->assertSame($reply->body, $reply->fresh()->body);
        $posts = array_map($snapshot, ['qa_threads', 'qa_replies']);

        $this->travel(1)->day();
        $this->seed(QaBoardSeeder::class);
        $this->assertTrue($posts === array_map($snapshot, ['qa_threads', 'qa_replies']));
        $this->assertTrue($before === array_map($snapshot, $tables));
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }
}
