<?php

declare(strict_types=1);

namespace Tests\Unit\Policies;

use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QaReplyPolicy を Gate 経由で検証する Unit テスト。
 */
class QaReplyPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_reply_to_own_other_and_resolved_threads(): void
    {
        $student = User::factory()->student()->create();

        foreach ([
            QaThread::factory()->for($student)->create(),
            QaThread::factory()->create(),
            QaThread::factory()->resolved()->create(),
        ] as $thread) {
            $this->assertTrue($student->can('create', [QaReply::class, $thread]));
        }
    }

    public function test_only_author_can_update_and_delete_reply(): void
    {
        $author = User::factory()->student()->create();
        $other = User::factory()->student()->create();
        $reply = QaReply::factory()->for($author)->create();

        $this->assertTrue($author->can('update', $reply));
        $this->assertTrue($author->can('delete', $reply));
        $this->assertFalse($other->can('update', $reply));
        $this->assertFalse($other->can('delete', $reply));
    }

    public function test_coach_can_reply_and_manage_own_reply_only_while_assigned(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->create();
        $assignment = CertificationCoachAssignment::factory()->create([
            'certification_id' => $thread->certification_id,
            'user_id' => $coach->id,
        ]);
        $reply = QaReply::factory()->for($thread, 'thread')->for($coach)->create();

        $this->assertTrue($coach->can('create', [QaReply::class, $thread]));
        $this->assertTrue($coach->can('update', $reply));
        $this->assertTrue($coach->can('delete', $reply));

        $assignment->update(['unassigned_at' => now()]);
        $reply = $reply->fresh();

        $this->assertFalse($coach->can('create', [QaReply::class, $reply->thread]));
        $this->assertFalse($coach->can('update', $reply));
        $this->assertFalse($coach->can('delete', $reply));
    }

    public function test_admin_can_only_delete(): void
    {
        $admin = User::factory()->admin()->create();
        $reply = QaReply::factory()->create();

        $this->assertFalse($admin->can('create', [QaReply::class, $reply->thread]));
        $this->assertFalse($admin->can('update', $reply));
        $this->assertTrue($admin->can('delete', $reply));
    }

    public function test_graduated_author_is_denied(): void
    {
        $author = User::factory()->student()->graduated()->create();
        $reply = QaReply::factory()->for($author)->create();

        $this->assertFalse($author->can('create', [QaReply::class, $reply->thread]));
        $this->assertFalse($author->can('update', $reply));
        $this->assertFalse($author->can('delete', $reply));
    }

    public function test_author_cannot_reply_or_edit_after_certification_is_unpublished(): void
    {
        $author = User::factory()->student()->create();
        $reply = QaReply::factory()->for($author)->create();
        $reply->thread->certification->update(['status' => 'draft']);
        $reply = $reply->fresh();

        $this->assertFalse($author->can('create', [QaReply::class, $reply->thread]));
        $this->assertFalse($author->can('update', $reply));
        $this->assertFalse($author->can('delete', $reply));
    }
}
