<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Notifications\BusinessNotification;
use Illuminate\Database\Seeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * 固定の受講生とコーチのアプリ内通知サンプルを作る。候補の収集は NotificationSeedCandidateCollector が担う。
 *
 * 本番の通知クラスで内容を作り、notifications テーブルへ直接保存する(メール / Broadcast / Queue は動かさない)。
 * 通知 ID は受信者・種別・元データから作る UUID v5。作るのはユーザーごとに初回だけで、
 * 再実行では行の追加も更新もしないため、件数と既読状態が変わらない。
 *
 * 依存順序: 全業務データの Seeder → `NotificationDemoDataSeeder` → 本 Seeder。
 *
 * @phpstan-import-type Candidate from NotificationSeedCandidateCollector
 */
final class NotificationSeeder extends Seeder
{
    private const STUDENT = 'student@certify-lms.test';

    private const COACH = 'coach@certify-lms.test';

    private const STUDENT_QUOTAS = ['chat_message_received' => 16, 'qa_reply_received' => 10];

    private const COACH_TOTAL = 30;

    public function __construct(
        private readonly NotificationSeedCandidateCollector $collector,
    ) {}

    public function run(): void
    {
        $student = User::query()->where('email', self::STUDENT)->first();
        $coach = User::query()->where('email', self::COACH)->first();

        if ($student === null || $coach === null) {
            $this->command?->warn('NotificationSeeder: 固定の受講生とコーチが必要です。');

            return;
        }

        DB::transaction(function () use ($student, $coach): void {
            $this->seedFor($student, array_sum(self::STUDENT_QUOTAS), self::STUDENT_QUOTAS);
            $this->seedFor($coach, self::COACH_TOTAL);
        });
    }

    /**
     * 未作成のユーザーに、種別ごとの候補から順に 1 件ずつ選んで上限まで作る。
     * 作成済みなら何も足さない(元データが削除されても代わりの未読通知を増やさない)。
     *
     * @param array<string, int> $typeQuotas
     */
    private function seedFor(User $user, int $total, array $typeQuotas = []): void
    {
        $candidates = collect($this->roundRobin($this->collector->collect($user)))
            ->keyBy(fn (array $candidate) => $this->candidateId($user, $candidate));
        $existing = $user->notifications()->get()->toBase();

        if ($this->alreadySeeded($user, $existing, $candidates)) {
            return;
        }

        $counts = [];
        $new = [];

        foreach ($candidates as $id => $candidate) {
            $type = $candidate['notification']->notificationType();

            if (array_sum($counts) >= $total
                || ($counts[$type] ?? 0) >= ($typeQuotas[$type] ?? $total)
                || ! $candidate['eligible']
                || $this->alreadyNotified($existing, $user, $candidate['notification'])) {
                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;
            $new[$id] = $candidate;
        }

        $this->store($user, $new);

        if (array_sum($counts) < $total) {
            $this->command?->warn(sprintf(
                'NotificationSeeder: %s の通知は %d / %d 件です。対象の業務データが不足しています。内訳: %s',
                $user->email,
                array_sum($counts),
                $total,
                json_encode($counts),
            ));
        }
    }

    /**
     * Seeder の通知が 1 件でもあるか。質問と面談は元データの ID が resource_id と同じため、
     * 元データが削除されても ID を再現できる。チャットと回答は残っている候補の ID と照合する。
     *
     * @param Collection<int, DatabaseNotification> $existing
     * @param Collection<string, Candidate> $candidates 通知 ID をキーにした候補
     */
    private function alreadySeeded(User $user, Collection $existing, Collection $candidates): bool
    {
        return $existing->contains(fn (DatabaseNotification $row) => $candidates->has($row->id)
            || $row->id === $this->notificationId($user, $row->data['notification_type'], $row->data['resource_id']));
    }

    /**
     * @param Candidate $candidate
     */
    private function candidateId(User $user, array $candidate): string
    {
        return $this->notificationId($user, $candidate['notification']->notificationType(), $candidate['source']);
    }

    private function notificationId(User $user, string $type, string $source): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "certify-lms:notification:{$user->id}:{$type}:{$source}")->toString();
    }

    /**
     * 同じ出来事の通知を Seeder 以外が作っているか。対象は resource_id が出来事を表す質問と面談。
     * チャットと回答の data には元の ID がなく区別できないが、候補は画面から投稿していないデータに限られる。
     *
     * @param Collection<int, DatabaseNotification> $existing
     */
    private function alreadyNotified(Collection $existing, User $user, BusinessNotification $notification): bool
    {
        $data = $notification->toArray($user);

        if (in_array($data['notification_type'], ['chat_message_received', 'qa_reply_received'], true)) {
            return false;
        }

        return $existing->contains(fn (DatabaseNotification $row) => $row->data['notification_type'] === $data['notification_type']
            && $row->data['resource_id'] === $data['resource_id']);
    }

    /**
     * 日時の新しい順に並べて 5 件に 1 件を既読にする。
     *
     * @param array<string, Candidate> $new 通知 ID をキーにした追加分
     */
    private function store(User $user, array $new): void
    {
        $timeline = collect($new)
            ->sortByDesc(fn (array $candidate) => $candidate['at']->getTimestamp())
            ->keys()
            ->flip();

        foreach ($new as $id => $candidate) {
            $at = $candidate['at'];

            $user->notifications()->firstOrCreate(['id' => $id], [
                'type' => $candidate['notification']::class,
                'data' => $candidate['notification']->toArray($user),
                'read_at' => $timeline[$id] % 5 === 4 ? $at->copy()->addHour()->min(now()) : null,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }

    /**
     * @param array<int, Collection<int, Candidate>> $lists
     *
     * @return array<int, Candidate>
     */
    private function roundRobin(array $lists): array
    {
        $result = [];
        $longest = max(array_map(fn (Collection $list) => $list->count(), $lists));

        for ($index = 0; $index < $longest; $index++) {
            foreach ($lists as $list) {
                if ($list->has($index)) {
                    $result[] = $list->get($index);
                }
            }
        }

        return $result;
    }
}
