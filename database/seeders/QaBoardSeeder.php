<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;

/**
 * UserSeeder・CertificationSeeder の既存データを使う。受講登録の有無は問わない。
 */
final class QaBoardSeeder extends Seeder
{
    private const STUDENT = 'student@certify-lms.test';

    private const COACH = 'coach@certify-lms.test';

    private const TARGET_THREADS = 35;

    public function run(): void
    {
        $students = User::query()->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress)->orderBy('id')->get();
        $student = $students->firstWhere('email', self::STUDENT);
        $peer = $students->firstWhere('email', '!=', self::STUDENT);
        $certifications = Certification::query()->published()
            ->with(['coaches' => fn ($query) => $query->where('users.role', UserRole::Coach)
                ->where('users.status', UserStatus::InProgress)->orderBy('users.id')])
            ->orderBy('id')->get()
            ->sortByDesc(fn (Certification $cert) => $cert->coaches->contains('email', self::COACH))
            ->values();

        if (! $student || ! $peer || $certifications->isEmpty()) {
            $this->command?->warn('QaBoardSeeder: 固定受講生、他の受講生、公開資格が必要です。');

            return;
        }

        $now = CarbonImmutable::now();
        DB::transaction(function () use ($certifications, $student, $peer, $now): void {
            // 全資格に最低1件を確保し、固定コーチの最初の担当資格には未回答6件を含む全例を用意する。
            $extra = max(10, self::TARGET_THREADS - $certifications->count());
            foreach ($certifications as $index => $cert) {
                $coach = $cert->coaches->firstWhere('email', self::COACH) ?? $cert->coaches->first();
                $examples = $this->examples($cert, $student, $peer, $coach ?? $peer);
                $count = $index === 0 ? count($examples) : 1 + min(5, $extra);
                $extra -= $count - 1;
                foreach (array_slice($examples, 0, $count) as $slot => [$title, $body, $author, $resolved, $answers]) {
                    // 先頭2件は同時刻。並び順の第2キーも確認できるようにする。
                    $at = $now->subHours(2 + $index + 6 * max(0, $slot - 1));
                    $this->post($cert, (string) $slot, $title, $body, $author, $resolved, $answers, $at);
                }
            }

            $this->historicalPosts($certifications->first(), $student, $peer, $now);
        });
    }

    /**
     * @return list<array{string, string, User, bool, list<array{User, string}>}>
     */
    private function examples(Certification $cert, User $student, User $peer, User $mentor): array
    {
        $topic = match ($cert->name) {
            '基本情報技術者試験' => '擬似言語のトレース',
            '応用情報技術者試験' => 'ネットワーク図の読み取り',
            'TOEIC L&R 800 点コース' => '長文の設問の先読み',
            '日商簿記 2 級' => '決算整理仕訳',
            'PMP' => 'リスク対応戦略の選択',
            default => $cert->name.'の頻出分野',
        };

        return [
            ["{$topic}の復習間隔", "{$topic}で同じミスをします。翌日と一週間後に復習する方法で定着しますか？", $student, false, []],
            ["{$topic}の時間配分", "{$topic}に時間を使いすぎます。途中で次の問題に進む目安を教えてください。", $peer, false, []],
            ["{$topic}の正答率が伸びません", "{$topic}の正答率が60%で止まりました。解説を読んだ後の復習方法を知りたいです。", $student, false, [
                [$mentor, '解説を閉じて、選択肢を一つずつ除外した理由を自分の言葉で説明してみましょう。'],
            ]],
            ["{$topic}の間違いノート", "{$topic}の復習用に、問題ごとの記録を残しています。どの項目を記録していますか？", $peer, true, [
                [$student, '私は間違えた理由と次に確認する箇所だけを一行ずつ書いています。'],
                [$peer, 'ありがとうございます。原因を短く書くようにしたら見直しが楽になりました。'],
                [$mentor, '補足です。付箋の色でミスの種類を分けると、苦手な傾向も見えてきます。'],
            ]],
            ["{$topic}の演習記録", "{$topic}の演習を review_01 というファイルにまとめています。解き直しの結果も残すべきですか？", $student, false, [
                [$student, '追記です。今は初回の点数と日付だけを残しています。'],
            ]],
            ["{$topic}の勉強を再開するには", "しばらく勉強できず、今週の演習は0問です。{$topic}を復習するなら何から始めますか？", $student, true, [
                [$peer, '前に間違えた問題を一問だけ解いてみると、再開しやすかったです。'],
            ]],
            ["{$topic}の解説の読み方", "{$topic}で正解した問題も、解説をすべて読み直していますか？", $student, true, []],
            ["{$topic}の基礎固め", "{$topic}の入門問題から本番形式に移るタイミングを教えてください。", $peer, false, []],
            ["{$topic}の直前対策", "試験まであと一週間です。{$topic}で優先して復習する箇所をどう選びますか？", $student, false, []],
            ["{$topic}の練習量", "平日に使える時間は30分です。{$topic}を毎日少しずつ進めるコツはありますか？", $peer, false, []],
            ["{$topic}の初見問題", "{$topic}で見慣れない出題形式に戸惑います。最初に何を確認するとよいでしょうか？", $student, false, []],
        ];
    }

    private function historicalPosts(Certification $cert, User $student, User $peer, CarbonImmutable $now): void
    {
        $former = User::onlyTrashed()->where('role', UserRole::Student)->where('status', UserStatus::Withdrawn)
            ->orderByDesc('deleted_at')->orderBy('id')->first();
        if ($former) {
            $at = $now->min($former->deleted_at)->subDay();
            $this->post($cert, 'withdrawn', '模試の見直し方', '模試の復習は当日中に終えていますか？', $former, false, [
                [$former, '補足です。特に時間切れだった問題の扱いで迷っています。'],
            ], $at);
        }

        // 下書きは削除確認用に残す。公開履歴のあるアーカイブだけに過去の質問を作る。
        $archive = Certification::query()->where('status', CertificationStatus::Archived)
            ->whereNotNull('published_at')->whereNotNull('archived_at')->orderBy('id')->first();
        if ($archive) {
            $at = $now->min($archive->archived_at)->subHour();
            if ($at->gte($archive->published_at)) {
                $this->post($archive, 'archive', '過去問の選び方', "{$archive->name}の過去問は何年分解きましたか？", $student, true, [
                    [$peer, '直近の二回分を解き、苦手な分野だけさらにさかのぼりました。'],
                ], $at);
            }
        }
    }

    /**
     * @param list<array{User, string}> $answers
     */
    private function post(Certification $cert, string $slot, string $title, string $body, User $author,
        bool $resolved, array $answers, CarbonImmutable $at): void
    {
        // 資格ULIDの時刻部と固定のサンプル識別子から再現可能なULIDを作る。編集済みの投稿も再投入しない。
        $time = substr((new Ulid($cert->id))->toBinary(), 0, 6);
        $id = (string) Ulid::fromBinary($time.substr(hash('sha256', "qa-board:{$cert->id}:{$slot}", true), 0, 10));
        if (QaThread::query()->whereKey($id)->exists()) {
            return;
        }

        $resolvedAt = $resolved ? $at->addMinutes(25) : null;
        QaThread::query()->insert([
            'id' => $id, 'certification_id' => $cert->id, 'user_id' => $author->id,
            'title' => $title, 'body' => $body,
            'status' => $resolved ? QaThreadStatus::Resolved->value : QaThreadStatus::Open->value,
            'resolved_at' => $resolvedAt, 'created_at' => $at, 'updated_at' => $resolvedAt ?? $at,
        ]);

        foreach ($answers as $index => [$user, $text]) {
            $sent = $at->addMinutes(10 * ($index + 1));
            QaReply::query()->insert([
                'id' => (string) Str::ulid(), 'qa_thread_id' => $id, 'user_id' => $user->id,
                'body' => $text, 'created_at' => $sent, 'updated_at' => $sent,
            ]);
        }
    }
}
