<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certification;

use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DestroyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_delete_draft_certification(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->draft()->create();

        $response = $this->actingAs($admin)->delete(route('admin.certifications.destroy', $cert));

        $response->assertRedirect(route('admin.certifications.index'));
        $this->assertDatabaseMissing('certifications', ['id' => $cert->id]);
    }

    public function test_cannot_delete_published_certification(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->published()->create();

        $response = $this->actingAs($admin)->deleteJson(route('admin.certifications.destroy', $cert));

        $response->assertStatus(409);
        $this->assertDatabaseHas('certifications', [
            'id' => $cert->id,
        ]);
    }

    public function test_cannot_delete_archived_certification(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->archived()->create();

        $response = $this->actingAs($admin)->deleteJson(route('admin.certifications.destroy', $cert));

        $response->assertStatus(409);
    }

    public function test_coach_cannot_delete(): void
    {
        $coach = User::factory()->coach()->create();
        $cert = Certification::factory()->draft()->create();

        $response = $this->actingAs($coach)->delete(route('admin.certifications.destroy', $cert));

        $response->assertForbidden();
    }

    public function test_cannot_delete_draft_certification_with_qa_thread_as_json(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->draft()->create();
        $thread = QaThread::factory()->for($cert)->create();
        $reply = QaReply::factory()->for($thread, 'thread')->create();

        $response = $this->actingAs($admin)->deleteJson(route('admin.certifications.destroy', $cert));

        $response->assertStatus(409);
        $response->assertJsonPath('message', '質問掲示板に投稿があるため、この資格は削除できません。');
        $this->assertDatabaseHas('certifications', ['id' => $cert->id]);
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseHas('qa_replies', ['id' => $reply->id]);
    }

    public function test_cannot_delete_draft_certification_with_qa_thread_as_html(): void
    {
        $admin = User::factory()->admin()->create();
        $cert = Certification::factory()->draft()->create();
        $thread = QaThread::factory()->for($cert)->create();
        $from = route('admin.certifications.show', $cert);

        $response = $this->actingAs($admin)->from($from)->delete(route('admin.certifications.destroy', $cert));

        $response->assertRedirect($from);
        $response->assertSessionHas('error', '質問掲示板に投稿があるため、この資格は削除できません。');
        $this->assertDatabaseHas('certifications', ['id' => $cert->id]);
        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }
}
