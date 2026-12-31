<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use CreatesNotifications, RefreshDatabase;

    public function test_guests_are_redirected_to_login_on_all_three_routes(): void
    {
        $item = $this->notification(User::factory()->create());

        $this->get('/notifications')->assertRedirect(route('login'));
        $this->post("/notifications/{$item->id}/read")->assertRedirect(route('login'));
        $this->post('/notifications/read-all')->assertRedirect(route('login'));

        $this->assertNull($item->fresh()->read_at);
    }

    public function test_admin_is_forbidden_before_notification_lookup(): void
    {
        $admin = User::factory()->admin()->create();
        $own = $this->notification($admin);
        $other = $this->notification(User::factory()->create());

        $this->actingAs($admin)->get('/notifications')->assertForbidden();
        foreach ([$own->id, $other->id, (string) Str::uuid()] as $id) {
            $this->post("/notifications/$id/read")->assertForbidden();
        }
        $this->post('/notifications/read-all')->assertForbidden();

        $this->assertNull($own->fresh()->read_at);
        $this->assertNull($other->fresh()->read_at);
    }

    public function test_foreign_and_missing_ids_are_indistinguishable(): void
    {
        $owner = User::factory()->student()->create();
        $new = $this->notification($owner);
        $old = $this->notification($owner, read: true);
        $this->actingAs(User::factory()->coach()->create());

        foreach ([$new->id, $old->id, (string) Str::uuid()] as $id) {
            $this->post(route('notifications.markAsRead', $id))->assertNotFound();
        }

        $this->assertNull($new->fresh()->read_at);
        $this->assertEquals($old->read_at, $old->fresh()->read_at);
    }

    public function test_graduate_can_view_and_mark_past_notifications_read(): void
    {
        $user = User::factory()->student()->graduated()->create();
        $item = $this->notification($user);
        $this->actingAs($user)->get('/notifications')->assertOk()->assertSeeText($item->data['title']);
        $this->post('/notifications/read-all')->assertRedirect(route('notifications.index'));
        $this->assertNotNull($item->fresh()->read_at);
    }
}
