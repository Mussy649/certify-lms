<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\QaThread;

use App\Models\CertificationCoachAssignment;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\UseCases\QaThread\ShowAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShowActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_reply_authorization_reuses_the_loaded_thread(): void
    {
        $coach = User::factory()->coach()->create();
        $thread = QaThread::factory()->create();
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $thread->certification_id,
            'user_id' => $coach->id,
        ]);
        QaReply::factory()->count(3)->for($thread, 'thread')->for($coach)->create();
        QaReply::factory()->for($thread, 'thread')->create();

        $loaded = (new ShowAction)($thread->fresh());

        DB::enableQueryLog();
        foreach ($loaded->replies as $reply) {
            $own = $reply->user_id === $coach->id;
            $this->assertSame($own, $coach->can('update', $reply));
            $this->assertSame($own, $coach->can('delete', $reply));
        }

        $this->assertCount(0, DB::getQueryLog());
    }
}
