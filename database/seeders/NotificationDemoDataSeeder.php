<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Ulid;

/**
 * 通知サンプルの発生元として不足する、コーチから固定受講生へのチャット履歴を追加する。
 *
 * 既存のルームと参加者を使い、ルームや参加者の追加、既読時刻の変更はしない。
 * 投稿日時は固定受講生の作成日時から数日前にさかのぼって決め、既存の会話より古い履歴にする。
 * ID の時刻部は投稿日時、残りは受講生・資格・通番から作るため、ID の順序と日時の順序が一致し
 * (ChatRoom::latestMessage は ID の最大値を使う)、いつ再実行しても同じ ID になる。
 *
 * 依存順序: `ChatSeeder` の後に実行する。
 */
final class NotificationDemoDataSeeder extends Seeder
{
    private const STUDENT = 'student@certify-lms.test';

    private const COACH = 'coach@certify-lms.test';

    /** 資格名ごとの本文。順序が入れ替わっても意味が通るように、1 件ずつ独立した内容にする。 */
    private const MESSAGES = [
        '基本情報技術者試験' => [
            '擬似言語は、変数の値を 1 行ずつ表に書き出すと追いやすくなります。次の演習で試してみてください。',
            'ネットワーク分野は、OSI 参照モデルの各層と代表的なプロトコルを対応づけて整理しておきましょう。',
            '模試で迷った問題には印を付けておいてください。正解していても、根拠があいまいなら復習の対象です。',
            '今週はデータベースの正規化を重点的に進めましょう。第 3 正規形まで自分の言葉で説明できると安心です。',
        ],
        '応用情報技術者試験' => [
            '午後問題は、設問を先に読んでから本文に戻ると、探す情報がはっきりします。',
            'プロジェクトマネジメントの計算問題は、アローダイアグラムの余裕時間まで手で求める練習をしておきましょう。',
            '記述問題は、本文の言葉を使って指定字数の 8 割以上を目安にまとめると書きやすいですよ。',
            'セキュリティ分野では、攻撃の手口と対策をセットで覚えると応用が利きます。',
        ],
        'TOEIC L&R 800 点コース' => [
            'Part 5 は 1 問 20 秒を目安にしましょう。迷ったら印を付けて、先に進んでください。',
            'リスニングは、音声を聞いた後に同じ文を声に出すと、聞き取れなかった音が分かります。',
            '長文は設問の固有名詞や数字を先に確認すると、本文の該当箇所を見つけやすくなります。',
            '単語は毎日少しずつ、例文と一緒に確認していきましょう。前日の分の見直しも忘れずに。',
        ],
    ];

    public function run(): void
    {
        $student = User::query()->where('email', self::STUDENT)->first();
        $coach = User::query()->where('email', self::COACH)->first();

        if ($student === null || $coach === null) {
            $this->command?->warn('NotificationDemoDataSeeder: 固定の受講生とコーチが必要です。');

            return;
        }

        DB::transaction(function () use ($student, $coach): void {
            $roomNumber = 0;

            foreach (self::MESSAGES as $certificationName => $bodies) {
                $room = $this->findRoom($student, $coach, $certificationName);

                if ($room === null) {
                    $this->command?->warn("NotificationDemoDataSeeder: {$certificationName} の担当チャットルームがないため追加しません。");
                } else {
                    $this->addMessages($room, $student, $coach, $certificationName, $roomNumber, $bodies);
                }

                $roomNumber++;
            }
        });
    }

    /** 受講生の受講登録のルームのうち、コーチが現在担当し参加しているもの */
    private function findRoom(User $student, User $coach, string $certificationName): ?ChatRoom
    {
        return ChatRoom::query()
            ->whereHas('members', fn ($query) => $query->where('user_id', $coach->id))
            ->whereHas('enrollment', fn ($query) => $query
                ->where('user_id', $student->id)
                ->whereHas('certification', fn ($certification) => $certification
                    ->where('name', $certificationName)
                    ->assignedTo($coach)))
            ->orderBy('id')
            ->first();
    }

    /**
     * @param array<int, string> $bodies
     */
    private function addMessages(
        ChatRoom $room,
        User $student,
        User $coach,
        string $certificationName,
        int $roomNumber,
        array $bodies,
    ): void {
        foreach ($bodies as $index => $body) {
            // 2 日おきに 1 件。ルーム間と通番で時刻をずらし、同じ秒に集中させない
            $sentAt = $student->created_at->copy()
                ->subDays(8 - $index * 2)
                ->subMinutes($roomNumber * 170 + $index * 23);
            $id = $this->messageId($student, $certificationName, $index, $sentAt);

            if (ChatMessage::query()->whereKey($id)->exists()) {
                continue;
            }

            // 作成イベントは last_message_at を過去の日時へ巻き戻すため、イベントなしで保存する
            (new ChatMessage)->forceFill([
                'id' => $id,
                'chat_room_id' => $room->id,
                'sender_user_id' => $coach->id,
                'body' => $body,
                'created_at' => $sentAt,
                'updated_at' => $sentAt,
            ])->saveQuietly();
        }

        $this->advanceLastMessageAt($room);
    }

    /** 最新メッセージの日時より古い(または未設定の)場合だけ更新する */
    private function advanceLastMessageAt(ChatRoom $room): void
    {
        $latest = ChatMessage::query()->where('chat_room_id', $room->id)->max('created_at');

        ChatRoom::query()
            ->whereKey($room->id)
            ->where(fn ($query) => $query->whereNull('last_message_at')->orWhere('last_message_at', '<', $latest))
            ->update(['last_message_at' => $latest]);
    }

    private function messageId(User $student, string $certificationName, int $index, CarbonInterface $sentAt): string
    {
        $time = substr(Ulid::fromString(Ulid::generate($sentAt))->toBinary(), 0, 6);
        $hash = hash('sha256', "notification-demo:{$student->id}:{$certificationName}:{$index}", true);

        // HasUlids が採番する ID と同じ小文字にする
        return strtolower((string) Ulid::fromBinary($time.substr($hash, 0, 10)));
    }
}
