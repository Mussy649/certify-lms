<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\QaThreadPostedNotification;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

class NotificationSeederInboxTest extends NotificationSeederTestCase
{
    public static function inboxes(): array
    {
        return [
            'student' => ['student', 26, 21],
            'coach' => ['coach', 30, 24],
        ];
    }

    #[DataProvider('inboxes')]
    public function test_rendered_pages_cover_exactly_the_seeded_ids_in_each_tab(string $role, int $total, int $unread): void
    {
        $this->seedBusinessData();
        $this->seedNotifications();
        $user = $this->recipient($role);
        $this->actingAs($user);
        $url = route('notifications.index');
        foreach (['all' => $total, 'unread' => $unread] as $tab => $size) {
            $expected = $tab === 'all' ? $user->notifications() : $user->unreadNotifications();
            $ids = [];
            foreach ([1 => 20, 2 => $size - 20] as $number => $count) {
                $page = $this->get($url)->assertOk()->assertViewHas('tab', $tab)
                    ->assertViewHas('unreadCount', $unread)->assertSee("通知 ($unread 件未読)");
                $paginator = $page->viewData('notifications');
                $this->assertSame($number, $paginator->currentPage());
                $this->assertSame($size, $paginator->total());
                $this->assertCount($count, $paginator);
                foreach ($paginator as $row) {
                    $page->assertSee('action="'.route('notifications.markAsRead', $row->id).'"', false);
                    $ids[] = $row->id;
                }
                if ($number === 1) {
                    $url = $this->link($page, "//a[@rel='next']");
                }
            }
            $this->assertEqualsCanonicalizing($expected->pluck('id')->all(), $ids);
            if ($tab === 'all') {
                $url = $this->link($page, "//a[@role='tab' and normalize-space(.)='未読のみ']");
            }
        }
    }

    private function link(TestResponse $page, string $selector): string
    {
        $dom = new DOMDocument;
        $dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $links = (new DOMXPath($dom))->query($selector.'/@href');
        $this->assertCount(1, $links);
        $href = $links->item(0)->nodeValue;
        $this->assertStringStartsWith(route('notifications.index').'?', $href);

        return $href;
    }

    public function test_initial_import_does_not_duplicate_an_existing_business_event(): void
    {
        $this->seedBusinessData();
        $coach = $this->recipient('coach');
        $thread = QaThread::visibleTo($coach)->whereHas('user')->latest()->orderByDesc('id')->firstOrFail();
        Notification::sendNow($coach, new QaThreadPostedNotification($thread), ['database']);
        $original = $coach->notifications()->sole();
        $original->markAsRead();
        $before = $original->fresh()->getAttributes();

        $this->seedNotifications();
        $this->assertGreaterThan(1, $coach->notifications()->count());
        $matching = $coach->notifications()->get()->sole(fn ($row) => $row->data['notification_type'] === 'qa_thread_posted'
            && $row->data['resource_id'] === $thread->id);
        $this->assertSame($before, $matching->getAttributes());
    }

    public function test_rerun_preserves_every_notification_and_message_including_manual_data(): void
    {
        $this->seedBusinessData();
        $this->seedNotifications();
        $this->assertDatabaseCount('notifications', 56);
        $this->travel(1)->day();
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $room = ChatRoom::forUser($student)->forUser($coach)->firstOrFail();
        $message = ChatMessage::factory()->create([
            'chat_room_id' => $room->id,
            'sender_user_id' => $coach->id,
            'body' => '追加した会話を保持する',
        ]);
        Notification::sendNow($student, new ChatMessageReceivedNotification($message), ['database']);
        $this->assertDatabaseCount('notifications', 57);
        $thread = QaThread::factory()->for($student)->for($room->enrollment->certification)->create();
        QaReply::factory()->for($thread, 'thread')->for($coach)->create();

        $this->assertStableRerun();
    }

    public function test_rerun_keeps_individual_and_bulk_read_timestamps(): void
    {
        $this->seedBusinessData();
        $this->seedNotifications();
        $student = $this->recipient('student');
        $coach = $this->recipient('coach');
        $this->assertSame(21, $student->unreadNotifications()->count());
        $this->assertSame(24, $coach->unreadNotifications()->count());
        $this->travel(1)->hour();
        $row = $student->unreadNotifications()->firstOrFail();
        $this->actingAs($student)->post(route('notifications.markAsRead', $row->id))->assertRedirect();
        $this->assertNotNull($row->fresh()->read_at);
        $this->actingAs($coach)->post(route('notifications.markAllAsRead'))->assertRedirect(route('notifications.index'));
        $this->assertSame(20, $student->unreadNotifications()->count());
        $this->assertSame(0, $coach->unreadNotifications()->count());

        $this->assertStableRerun();
    }

    private function assertStableRerun(): void
    {
        $tables = ['notifications', 'chat_messages', 'chat_rooms', 'chat_members', 'qa_threads', 'qa_replies', 'meetings', 'meeting_quota_transactions'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = $this->snapshot($table);
        }
        $this->travel(2)->hours();
        $this->seedNotifications();
        foreach ($tables as $table) {
            $this->assertTrue($before[$table] === $this->snapshot($table), "{$table} の行または日時が変化しました。");
        }
    }
}
