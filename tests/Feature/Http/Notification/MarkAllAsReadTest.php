<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarkAllAsReadTest extends TestCase
{
    use CreatesNotifications, RefreshDatabase;

    public function test_only_own_unread_rows_across_all_pages_are_updated(): void
    {
        $this->freezeSecond();
        $user = User::factory()->coach()->create();
        $old = $this->notification($user, read: true);
        $other = User::factory()->coach()->create();
        $foreign = $this->notification($other);
        $foreignRead = $this->notification($other, read: true);
        for ($i = 0; $i < 21; $i++) {
            $this->notification($user);
        }

        $this->actingAs($user)->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index'));

        $this->assertSame(21, $user->notifications()->where('read_at', now())->count());
        $this->assertEquals($old->read_at, $old->fresh()->read_at);
        $this->assertNull($foreign->fresh()->read_at);
        $this->assertEquals($foreignRead->read_at, $foreignRead->fresh()->read_at);
        $this->get(route('notifications.index'))->assertOk()
            ->assertViewHas('unreadCount', 0)->assertSee('通知 (0 件未読)');
    }

    public function test_empty_and_already_read_inboxes_are_safe(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index'));

        $item = $this->notification($user, read: true);
        $this->post(route('notifications.markAllAsRead'))->assertRedirect(route('notifications.index'));
        $this->assertEquals($item->read_at, $item->fresh()->read_at);
    }
}
