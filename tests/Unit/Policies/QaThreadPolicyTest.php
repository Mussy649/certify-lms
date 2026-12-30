<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * QaThreadPolicy を Gate 経由で検証する Unit テスト(Policy の自動検出も合わせて確認する)。
 */
class QaThreadPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER_ABILITIES = ['update', 'delete', 'resolve', 'unresolve'];

    public function test_guest_is_denied(): void
    {
        $thread = QaThread::factory()->create();

        $this->assertFalse(Gate::allows('viewAny', QaThread::class));
        $this->assertFalse(Gate::allows('create', QaThread::class));
        $this->assertFalse(Gate::allows('view', $thread));
    }

    public function test_student_can_view_and_post_without_enrollment(): void
    {
        $student = User::factory()->student()->create();
        $thread = QaThread::factory()->create();

        $this->assertTrue($student->can('viewAny', QaThread::class));
        $this->assertTrue($student->can('create', QaThread::class));
        $this->assertTrue($student->can('view', $thread));
        $this->assertAbilities(false, $student, $thread, self::OWNER_ABILITIES);
    }

    #[DataProvider('unpublishedStates')]
    public function test_only_admin_can_view_unpublished_certification_thread(string $state): void
    {
        $owner = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $certification = Certification::factory()->{$state}()->create();
        $this->assignCoach($coach, $certification);
        $thread = QaThread::factory()->for($owner)->for($certification)->create();

        $this->assertFalse($owner->can('view', $thread));
        $this->assertAbilities(false, $owner, $thread, self::OWNER_ABILITIES);
        $this->assertFalse($coach->can('view', $thread));
        $this->assertTrue(User::factory()->admin()->create()->can('view', $thread));
    }

    public static function unpublishedStates(): array
    {
        return ['draft' => ['draft'], 'archived' => ['archived']];
    }

    public function test_owner_can_manage_own_unanswered_thread(): void
    {
        $owner = User::factory()->student()->create();
        $thread = QaThread::factory()->for($owner)->create();

        $this->assertAbilities(true, $owner, $thread, self::OWNER_ABILITIES);
    }

    public function test_owner_can_still_edit_and_toggle_resolved_thread(): void
    {
        $owner = User::factory()->student()->create();
        $thread = QaThread::factory()->resolved()->for($owner)->create();

        $this->assertAbilities(true, $owner, $thread, self::OWNER_ABILITIES);
    }

    #[DataProvider('replyAuthors')]
    public function test_owner_cannot_delete_answered_thread(bool $selfReply): void
    {
        $owner = User::factory()->student()->create();
        $thread = QaThread::factory()->for($owner)->create();
        $reply = QaReply::factory()->for($thread, 'thread');
        ($selfReply ? $reply->for($owner) : $reply)->create();

        $this->assertFalse($owner->can('delete', $thread));
        $this->assertTrue($owner->can('update', $thread));
    }

    public static function replyAuthors(): array
    {
        return ['reply by another user' => [false], 'self reply' => [true]];
    }

    public function test_delete_checks_replies_again_even_if_relation_was_loaded_before(): void
    {
        $owner = User::factory()->student()->create();
        $thread = QaThread::factory()->for($owner)->create()->load('replies');
        QaReply::factory()->for($thread, 'thread')->create();

        $this->assertFalse($owner->can('delete', $thread));
    }

    public function test_assigned_coach_can_only_view(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->create();
        $this->assignCoach($coach, $thread->certification);

        $this->assertTrue($coach->can('viewAny', QaThread::class));
        $this->assertTrue($coach->can('view', $thread));
        $this->assertFalse($coach->can('create', QaThread::class));
        $this->assertAbilities(false, $coach, $thread, self::OWNER_ABILITIES);
    }

    public function test_unassigned_coach_cannot_view(): void
    {
        $coach = User::factory()->coach()->create();
        $removed = User::factory()->coach()->create();
        $thread = QaThread::factory()->create();
        CertificationCoachAssignment::factory()->unassigned()->create([
            'certification_id' => $thread->certification_id,
            'user_id' => $removed->id,
        ]);

        $this->assertFalse($coach->can('view', $thread));
        $this->assertFalse($removed->can('view', $thread));
    }

    public function test_admin_can_only_view_and_delete_even_if_answered(): void
    {
        $admin = User::factory()->admin()->create();
        $thread = QaThread::factory()->create();
        QaReply::factory()->for($thread, 'thread')->create();

        $this->assertTrue($admin->can('viewAny', QaThread::class));
        $this->assertTrue($admin->can('view', $thread));
        $this->assertTrue($admin->can('delete', $thread));
        $this->assertFalse($admin->can('create', QaThread::class));
        $this->assertAbilities(false, $admin, $thread, ['update', 'resolve', 'unresolve']);
    }

    #[DataProvider('inactiveUsers')]
    public function test_user_not_in_progress_is_denied(string $role, string $status): void
    {
        $user = User::factory()->{$role}()->{$status}()->create();
        $thread = QaThread::factory()->create(
            $role === 'student' ? ['user_id' => $user->id] : [],
        );
        if ($role === 'coach') {
            $this->assignCoach($user, $thread->certification);
        }

        $this->assertFalse($user->can('viewAny', QaThread::class));
        $this->assertFalse($user->can('create', QaThread::class));
        $this->assertAbilities(false, $user, $thread, ['view', ...self::OWNER_ABILITIES]);
    }

    public static function inactiveUsers(): array
    {
        $cases = [];
        foreach (['student', 'coach'] as $role) {
            foreach (['invited', 'graduated', 'withdrawn'] as $status) {
                $cases["{$status} {$role}"] = [$role, $status];
            }
        }

        return $cases;
    }

    public function test_thread_of_withdrawn_author_can_be_viewed_and_moderated(): void
    {
        $thread = QaThread::factory()->create();
        $thread->user->delete();
        $thread->refresh();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();

        $this->assertTrue($student->can('view', $thread));
        $this->assertFalse($student->can('update', $thread));
        $this->assertTrue($admin->can('delete', $thread));
    }

    private function assertAbilities(bool $expected, User $user, QaThread $thread, array $abilities): void
    {
        foreach ($abilities as $ability) {
            $this->assertSame($expected, $user->can($ability, $thread), $ability);
        }
    }

    private function assignCoach(User $coach, Certification $certification): void
    {
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
        ]);
    }
}
