<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NavigationTest extends TestCase
{
    use CreatesNotifications, RefreshDatabase;

    public static function tabChanges(): array
    {
        return [
            'all to unread' => ['all', 'unread', '未読のみ', 25],
            'unread to all' => ['unread', 'all', '全件', 25],
            'only five unread' => ['all', 'unread', '未読のみ', 5],
        ];
    }

    #[DataProvider('tabChanges')]
    public function test_switching_tabs_from_page_two_opens_page_one(
        string $from,
        string $to,
        string $label,
        int $unread,
    ): void {
        $user = User::factory()->create();
        $expected = [];
        $time = now()->subDays(2);
        for ($i = 0; $i < 30; $i++) {
            $read = $i >= $unread;
            $item = $this->notification($user, read: $read, createdAt: $time->copy()->addMinutes($i));
            if ($to === 'all' || ! $read) {
                $expected[] = $item->data['title'];
            }
        }

        $source = $this->actingAs($user)->get(route('notifications.index', ['tab' => $from, 'page' => 2]))
            ->assertOk()->assertViewHas('tab', $from);
        $page = $source->viewData('notifications');
        $this->assertSame(2, $page->currentPage());
        $this->assertSame(($from === 'all' ? 30 : $unread) - 20, $page->count());

        $link = $this->link($source->getContent(), "//a[@role='tab' and normalize-space(.)='$label']");
        $href = $link->getAttribute('href');
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        $this->assertSame('1', $query['page'] ?? '1');

        $target = $this->get($href)->assertOk()->assertViewIs('notifications.index')->assertViewHas('tab', $to);
        $firstPage = $target->viewData('notifications');
        $this->assertSame(1, $firstPage->currentPage());
        $this->assertSame(count($expected), $firstPage->total());
        $titles = array_slice(array_reverse($expected), 0, 20);
        $this->assertSame(count($titles), $firstPage->count());
        $target->assertSeeTextInOrder($titles);
    }

    public static function roles(): array
    {
        return [['student'], ['coach']];
    }

    #[DataProvider('roles')]
    public function test_bell_shows_unread_badge_and_links_directly_to_inbox(string $role): void
    {
        $user = User::factory()->{$role}()->create();
        $item = $this->notification($user);
        $this->notification($user, read: true);
        $this->notification(User::factory()->create());

        $source = $this->actingAs($user)->get(route('qa-board.index'))->assertOk();
        $bell = $this->link($source->getContent(), "//a[@aria-label='通知 (1 件未読)']");
        $badges = (new DOMXPath($bell->ownerDocument))->query(
            ".//span[normalize-space(.)='1' and not(contains(concat(' ', normalize-space(@class), ' '), ' hidden '))]",
            $bell,
        );
        $this->assertCount(1, $badges);
        $href = $bell->getAttribute('href');
        $this->assertSame(route('notifications.index'), $href);

        $this->get($href)->assertOk()->assertViewIs('notifications.index')
            ->assertViewHas('unreadCount', 1)->assertSeeText($item->data['title']);
    }

    private function link(string $html, string $expression): DOMElement
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NONET);
        $links = (new DOMXPath($document))->query($expression);
        $this->assertCount(1, $links, $expression);
        $link = $links->item(0);
        $this->assertInstanceOf(DOMElement::class, $link);
        $this->assertNotSame('', $link->getAttribute('href'));

        return $link;
    }
}
