<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\QaThread;

use App\Exceptions\QaThread\QaThreadCertificationUnavailableException;
use App\Models\Certification;
use App\Models\User;
use App\UseCases\QaThread\StoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_certification_unpublished_or_deleted_after_validation_is_a_business_error(): void
    {
        $student = User::factory()->student()->create();
        $unpublished = Certification::factory()->draft()->create();
        $deleted = Certification::factory()->draft()->create();
        $deletedId = $deleted->id;
        $deleted->delete();

        foreach ([$unpublished->id, $deletedId] as $certificationId) {
            try {
                app(StoreAction::class)($student, ['certification_id' => $certificationId, 'title' => 't', 'body' => 'b']);
                $this->fail('例外が送出されませんでした。');
            } catch (QaThreadCertificationUnavailableException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        }

        $this->assertDatabaseCount('qa_threads', 0);
    }
}
