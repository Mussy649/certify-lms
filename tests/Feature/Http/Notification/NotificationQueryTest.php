<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationQueryTest extends TestCase
{
    use CreatesNotifications, RefreshDatabase;

    public function test_admin_has_no_notification_links_or_notification_queries(): void
    {
        $admin = User::factory()->admin()->create();
        $this->notification($admin);
        $this->actingAs($admin);

        $queries = $this->captureQueries(function (): void {
            $this->get(route('admin.users.index'))->assertOk()
                ->assertDontSee('href="'.route('notifications.index').'"', false)
                ->assertDontSee('aria-label="通知 (', false);
        });

        $this->assertNotEmpty($queries);
        $this->assertDoesNotMatchRegularExpression('/\bnotifications\b/i', implode("\n", $queries));
    }

    public function test_list_query_count_stays_bounded_and_badge_caps_at_99_plus(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->notification(User::factory()->create());
        $this->get(route('notifications.index'))->assertOk();

        $counts = [];
        for ($i = 1; $i <= 100; $i++) {
            // 先頭ページでは別々の実在する質問を参照し、行ごとの関連取得を検出する。
            $thread = $i <= 20 ? QaThread::factory()->for($user)->create() : null;
            $this->notification($user, resourceId: $thread?->id);

            if (! in_array($i, [1, 20, 99, 100], true)) {
                continue;
            }

            $queries = $this->captureQueries(function () use ($i): void {
                $response = $this->get(route('notifications.index'))->assertOk()
                    ->assertViewHas('unreadCount', $i)->assertSee("通知 ($i 件未読)");
                $badge = $i > 99 ? '99\+' : (string) $i;
                $this->assertMatchesRegularExpression(
                    '/aria-label="通知 \('.$i.' 件未読\)"[^>]*>.*?<span\b[^>]*>\s*'.$badge.'\s*<\/span>/s',
                    $response->getContent(),
                );
            });
            $counts[$i] = count($queries);
        }

        $this->assertGreaterThan(0, $counts[1]);
        foreach ([20, 99, 100] as $size) {
            $this->assertLessThanOrEqual($counts[1] + 1, $counts[$size], "未読{$size}件でSQL数が増加");
        }
    }

    public static function inboxCounts(): array
    {
        return [
            'all with unread' => ['all', 2],
            'all with only read' => ['all', 0],
            'unread across pages' => ['unread', 21],
            'unread empty' => ['unread', 0],
        ];
    }

    #[DataProvider('inboxCounts')]
    public function test_inbox_and_topbar_share_one_unread_count(string $tab, int $unread): void
    {
        $user = User::factory()->student()->create();
        $this->notification(User::factory()->create());
        $this->notification($user, read: true);
        for ($i = 0; $i < $unread; $i++) {
            $this->notification($user);
        }
        $this->actingAs($user);

        $log = $this->captureQueryLog(function () use ($tab, $unread): void {
            $response = $this->get(route('notifications.index', ['tab' => $tab]))
                ->assertOk()->assertViewHas('tab', $tab)
                ->assertViewHas('unreadCount', $unread)
                ->assertSee("通知 ($unread 件未読)");
            $this->assertSame($tab === 'all' ? $unread + 1 : $unread, $response->viewData('notifications')->total());

            if ($unread === 0) {
                $response->assertSeeText('未読の通知はありません。');
            } else {
                $this->assertMatchesRegularExpression(
                    "/現在\s*{$unread}\s*件の未読通知があります。/u",
                    strip_tags($response->getContent()),
                );
            }
        });

        // 全件タブの総件数は除外し、未読タブのページネーション用 COUNT は含める。
        $counts = array_filter($log, fn (array $entry) => $this->isUnreadCountFor($entry, $user));
        $this->assertCount(1, $counts, "tab={$tab} 未読{$unread}件で本人の未読COUNTが1回ではありません");
    }

    private function isUnreadCountFor(array $entry, User $user): bool
    {
        $sql = str_replace(['`', '"'], '', $entry['query']);

        return preg_match('/^\s*select\s+count\s*\(/i', $sql)
            && preg_match('/\bfrom\s+(?:\w+\.)?notifications\b/i', $sql)
            && preg_match('/\bread_at\s+is\s+null\b/i', $sql)
            && preg_match('/\bnotifiable_type\s*=\s*\?/i', $sql)
            && preg_match('/\bnotifiable_id\s*=\s*\?/i', $sql)
            && in_array($user->getMorphClass(), $entry['bindings'], true)
            && in_array($user->getKey(), $entry['bindings'], true);
    }

    /** @return list<string> */
    private function captureQueries(\Closure $request): array
    {
        return array_column($this->captureQueryLog($request), 'query');
    }

    /** @return list<array{query: string, bindings: array, time: float|null}> */
    private function captureQueryLog(\Closure $request): array
    {
        $connection = DB::connection();
        $logging = $connection->logging();
        $offset = count($connection->getQueryLog());
        $connection->enableQueryLog();

        try {
            $request();

            return array_slice($connection->getQueryLog(), $offset);
        } finally {
            if (! $logging) {
                $connection->disableQueryLog();
                $connection->flushQueryLog();
            }
        }
    }
}
