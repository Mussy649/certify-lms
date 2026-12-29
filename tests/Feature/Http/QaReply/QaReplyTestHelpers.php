<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaReply;

use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;

trait QaReplyTestHelpers
{
    private function assignedCoach(QaThread $thread): User
    {
        $coach = User::factory()->coach()->create();
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $thread->certification_id,
            'user_id' => $coach->id,
        ]);

        return $coach;
    }

    private function replyBy(User $author, ?QaThread $thread = null): QaReply
    {
        return QaReply::factory()->for($thread ?? QaThread::factory()->create(), 'thread')->for($author)->create();
    }

    /**
     * @return array{thread: QaThread, reply: QaReply}
     */
    private function params(QaReply $reply): array
    {
        return ['thread' => $reply->thread, 'reply' => $reply];
    }
}
