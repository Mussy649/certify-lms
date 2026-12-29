<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Certification;

use App\Exceptions\Certification\CertificationNotDeletableException;
use App\Models\Certification;
use App\Models\Part;
use App\Models\QaThread;
use App\UseCases\Certification\DestroyAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DestroyActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_soft_deletes_draft_certification(): void
    {
        $cert = Certification::factory()->draft()->create();

        (new DestroyAction)($cert);

        $this->assertDatabaseMissing('certifications', ['id' => $cert->id]);
    }

    public function test_throws_when_published(): void
    {
        $cert = Certification::factory()->published()->create();

        $this->expectException(CertificationNotDeletableException::class);

        (new DestroyAction)($cert);
    }

    public function test_throws_when_archived(): void
    {
        $cert = Certification::factory()->archived()->create();

        $this->expectException(CertificationNotDeletableException::class);

        (new DestroyAction)($cert);
    }

    public function test_throws_when_resolved_thread_of_withdrawn_author_exists(): void
    {
        $cert = Certification::factory()->draft()->create();
        $thread = QaThread::factory()->resolved()->for($cert)->create();
        $thread->user->delete();

        $this->expectException(CertificationNotDeletableException::class);
        $this->expectExceptionMessage('質問掲示板に投稿があるため、この資格は削除できません。');

        (new DestroyAction)($cert);
    }

    public function test_deletes_draft_certification_when_only_another_certification_has_threads(): void
    {
        $cert = Certification::factory()->draft()->create();
        $otherThread = QaThread::factory()->create();

        (new DestroyAction)($cert);

        $this->assertDatabaseMissing('certifications', ['id' => $cert->id]);
        $this->assertDatabaseHas('qa_threads', ['id' => $otherThread->id]);
    }

    public function test_converts_thread_posted_after_existence_check_into_domain_exception(): void
    {
        $cert = Certification::factory()->draft()->create();
        // 存在確認の後・DELETE の直前に質問が登録される競合を再現する
        Certification::deleting(function (Certification $deleting): void {
            QaThread::factory()->for($deleting)->create();
        });

        $this->expectException(CertificationNotDeletableException::class);
        $this->expectExceptionMessage('質問掲示板に投稿があるため、この資格は削除できません。');

        (new DestroyAction)($cert);
    }

    public function test_does_not_convert_other_foreign_key_violations(): void
    {
        $cert = Certification::factory()->draft()->create();
        Part::factory()->for($cert)->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('parts_certification_id_foreign');

        (new DestroyAction)($cert);
    }
}
