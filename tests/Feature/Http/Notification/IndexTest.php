<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndexTest extends TestCase
{
    use CreatesNotifications, RefreshDatabase;

    public static function roles(): array
    {
        return [['student'], ['coach']];
    }

    #[DataProvider('roles')]
    public function test_tabs_only_show_the_recipients_notifications(string $role): void
    {
        $user = User::factory()->{$role}()->create();
        $new = $this->notification($user);
        $old = $this->notification($user, read: true);
        $other = $this->notification(User::factory()->create());

        $this->actingAs($user)->get(route('notifications.index', ['tab' => 'all']))
            ->assertOk()->assertViewHas('unreadCount', 1)
            ->assertSeeText($new->data['title'])->assertSeeText($old->data['title'])
            ->assertDontSeeText($other->data['title'])->assertDontSeeText($other->data['message'])
            ->assertViewHas('notifications', fn ($items) => $items->total() === 2);

        $this->get(route('notifications.index', ['tab' => 'unread']))
            ->assertOk()->assertSeeText($new->data['message'])
            ->assertDontSeeText($old->data['title'])->assertDontSeeText($other->data['title'])
            ->assertViewHas('notifications', fn ($items) => $items->total() === 1);
        $this->assertNull($new->fresh()->read_at);
    }

    public function test_default_order_is_newest_first_then_id_descending(): void
    {
        $user = User::factory()->create();
        $time = now()->subHour();
        $low = $this->notification($user, id: '10000000-0000-4000-8000-000000000001', createdAt: $time);
        $old = $this->notification($user, read: true, id: 'f0000000-0000-4000-8000-000000000001');
        $high = $this->notification($user, id: '20000000-0000-4000-8000-000000000001', createdAt: $time);

        $this->actingAs($user)->get(route('notifications.index'))->assertOk()
            ->assertViewHas('tab', 'all')
            ->assertSeeTextInOrder([$high->data['title'], $low->data['title'], $old->data['title']]);
    }

    public function test_unread_pagination_preserves_tab_and_counts_all_pages(): void
    {
        $user = User::factory()->create();
        $this->notification($user, read: true);
        $this->notification(User::factory()->create());
        $this->freezeTime();
        $ids = [];
        for ($i = 0; $i < 21; $i++) {
            $ids[] = $this->notification($user)->id;
        }
        rsort($ids, SORT_STRING);

        $response = $this->actingAs($user)->get(route('notifications.index', ['tab' => 'unread']))
            ->assertOk()->assertViewHas('unreadCount', 21)->assertSee('通知 (21 件未読)');
        $page = $response->viewData('notifications');
        $this->assertSame(20, $page->perPage());
        $this->assertSame(array_slice($ids, 0, 20), $page->getCollection()->modelKeys());
        $next = $page->nextPageUrl();
        $this->assertNotNull($next);
        $response->assertSee($next);
        parse_str(parse_url($next, PHP_URL_QUERY), $query);
        $this->assertSame('unread', $query['tab']);
        $this->assertSame('2', $query['page']);

        $this->get($next)->assertOk()->assertViewHas('unreadCount', 21)
            ->assertViewHas('notifications', fn ($items) => $items->getCollection()->modelKeys() === [$ids[20]]);
    }

    public function test_empty_inbox_does_not_offer_bulk_read(): void
    {
        $this->actingAs(User::factory()->create())->get(route('notifications.index'))
            ->assertOk()->assertViewHas('unreadCount', 0)
            ->assertSeeText('通知はありません')->assertDontSeeText('全件既読にする');
    }

    public static function invalidFilters(): array
    {
        return [
            ['tab', 'read'], ['tab', ['all']], ['page', 0], ['page', -1],
            ['page', '1.5'], ['page', 'abc'], ['page', [1]],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filter_is_rejected(string $field, mixed $value): void
    {
        $this->actingAs(User::factory()->create())->from(route('notifications.index'))
            ->get(route('notifications.index', [$field => $value]))
            ->assertRedirect(route('notifications.index'))->assertSessionHasErrors($field);
    }
}
