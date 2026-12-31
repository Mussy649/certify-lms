<?php

declare(strict_types=1);

namespace Tests\Feature\Http\NotificationDelivery;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class MeetingDeliveryTest extends DeliveryTestCase
{
    private User $student;

    private User $coach;

    private Enrollment $enrollment;

    private array $input;

    protected function setUp(): void
    {
        parent::setUp();
        $this->student = User::factory()->student()->create(['max_meetings' => 3]);
        $certification = Certification::factory()->published()->create();
        $this->coach = $this->assignCoach($certification);
        CoachAvailability::factory()->forCoach($this->coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $this->enrollment = Enrollment::factory()->for($this->student)->for($certification)->learning()->create();
        $this->input = [
            'scheduled_at' => now()->next(Carbon::MONDAY)->setTime(10, 0)->format('Y-m-d\TH:i:s'),
            'topic' => '学習計画を見直したいです',
        ];
    }

    #[DataProvider('mailOutcomes')]
    public function test_booking_consumes_one_unit_and_notifies_only_booked_coach(bool $failure): void
    {
        $this->failMail = $failure;
        $response = $this->actingAs($this->student)->post(route('meetings.store', $this->enrollment), $this->input);
        $meeting = Meeting::sole();
        $response->assertRedirect(route('meetings.show', $meeting))->assertSessionHas('success', '面談を予約しました。');
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertSame($this->coach->id, $meeting->coach_id);
        $this->assertSame($this->student->id, $meeting->student_id);
        $this->assertSame(2, app(MeetingQuotaService::class)->remaining($this->student->fresh()));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'id' => $meeting->meeting_quota_transaction_id,
            'user_id' => $this->student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Consumed->value,
            'amount' => -1,
        ]);
        $this->assertDelivered('meeting_reserved', $meeting->id, $this->coach);
    }

    #[DataProvider('resourceNavigationContexts')]
    public function test_booking_failure_restores_quota_and_topic_but_requires_slot_reselection(string $context): void
    {
        $this->failSave = true;
        $back = route('meetings.create', $this->enrollment);
        $this->actingAs($this->student);
        $this->prepareNavigation($context, $back, $this->enrollment->id);
        $response = $this->postWithNavigation($context, route('meetings.store', $this->enrollment), $this->input);
        $this->assertDatabaseCount('meetings', 0);
        $this->assertQuotaUnchanged();
        $this->assertSaveFailure($response, $back, ['topic' => $this->input['topic'], 'scheduled_at' => '']);
    }

    public static function rejectedBookings(): array
    {
        return [['invalid'], ['occupied'], ['collision']];
    }

    #[DataProvider('rejectedBookings')]
    public function test_rejected_booking_does_not_consume_or_notify(string $reason): void
    {
        if ($reason === 'invalid') {
            $this->input['scheduled_at'] = '';
        } elseif ($reason === 'occupied') {
            Meeting::factory()->reserved()->forCoach($this->coach)->create(['scheduled_at' => $this->input['scheduled_at']]);
        } else {
            // 空き枠確認を通過した直後の競合を、実際に並列書き込みせず再現する。
            Meeting::creating(function (): void {
                throw new UniqueConstraintViolationException('mysql', 'insert into meetings', [], new RuntimeException('collision'));
            });
        }
        $back = route('meetings.create', $this->enrollment);
        $response = $this->actingAs($this->student)->from($back)->post(route('meetings.store', $this->enrollment), $this->input);
        $response->assertRedirect($back);
        match ($reason) {
            'invalid' => $response->assertSessionHasErrors('scheduled_at'),
            'occupied' => $response->assertSessionHas('error', '指定された時刻は面談可能時間外です。別の時刻をお選びください。'),
            'collision' => $response->assertSessionHas('error', '指定された時刻には空きコーチがいません。別の時刻をお選びください。'),
        };
        $this->assertDatabaseCount('meetings', $reason === 'occupied' ? 1 : 0);
        $this->assertQuotaUnchanged();
        $this->assertSilent();
    }

    private function assertQuotaUnchanged(): void
    {
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($this->student->fresh()));
    }

    private function reservation(): Meeting
    {
        return Meeting::factory()->reserved()->forCoach($this->coach)->forStudent($this->student)->create([
            'enrollment_id' => $this->enrollment->id,
            'scheduled_at' => $this->input['scheduled_at'],
        ]);
    }

    public static function cancellations(): array
    {
        return [['student', false], ['coach', false], ['student', true]];
    }

    #[DataProvider('cancellations')]
    public function test_cancellation_notifies_opposite_party_even_after_detachment(string $role, bool $failure): void
    {
        $this->failMail = $failure;
        $meeting = $this->reservation();
        $this->assertSame(1, $this->enrollment->certification->coaches()->detach($this->coach->id));
        $this->assignCoach($this->enrollment->certification);
        $actor = $role === 'student' ? $this->student : $this->coach;
        $this->actingAs($actor)->post(route('meetings.cancel', $meeting))
            ->assertRedirect(route('meetings.show', $meeting))
            ->assertSessionHas('success', '面談をキャンセルしました。面談回数を返却しました。');
        $meeting->refresh();
        $this->assertSame(MeetingStatus::Canceled, $meeting->status);
        $this->assertSame($actor->id, $meeting->canceled_by_user_id);
        $this->assertNotNull($meeting->canceled_at);
        $this->assertDelivered('meeting_canceled', $meeting->id, $role === 'student' ? $this->coach : $this->student);
    }

    #[DataProvider('resourceNavigationContexts')]
    public function test_failed_notification_restores_reserved_state(string $context): void
    {
        $this->failSave = true;
        $meeting = $this->reservation();
        $before = $meeting->refresh()->getAttributes();
        $back = route('meetings.show', $meeting);
        $this->actingAs($this->student);
        $this->prepareNavigation($context, $back, $meeting->id);
        $response = $this->postWithNavigation($context, route('meetings.cancel', $meeting));
        $this->assertSame($before, $meeting->fresh()->getAttributes());
        $this->assertQuotaUnchanged();
        $this->assertSaveFailure($response, $back);
    }

    public function test_third_party_cannot_cancel_or_notify(): void
    {
        $meeting = $this->reservation();
        $this->actingAs(User::factory()->student()->create())->post(route('meetings.cancel', $meeting))->assertForbidden();
        $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
        $this->assertSilent();
    }
}
