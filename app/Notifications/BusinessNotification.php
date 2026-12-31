<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * 業務イベントをアプリ内通知とメールで知らせる通知の基底クラス。
 *
 * 2 つのチャネルは NotificationDispatchService が分けて送る(database は業務トランザクション内、
 * mail はコミット後)。キューは使わないため ShouldQueue は実装しない。
 *
 * database には URL やルート名を保存せず、種別と対象 ID だけを持たせる。
 */
abstract class BusinessNotification extends Notification
{
    /** 抜粋の表示幅(全角は約 50 文字) */
    private const EXCERPT_WIDTH = 100;

    abstract public function notificationType(): string;

    abstract protected function title(): string;

    /** アプリ内通知の一覧に表示する文 */
    abstract protected function message(): string;

    /** 遷移先の対象 ID */
    abstract protected function resourceId(): string;

    /** メールのボタンから開くルート名。パラメータには resourceId() を渡す */
    abstract protected function routeName(): string;

    /**
     * メール本文の行。アプリ内通知と内容を変える場合は上書きする。
     *
     * @return array<int, string>
     */
    protected function mailLines(): array
    {
        return [$this->message()];
    }

    /**
     * @return array<int, string>
     */
    final public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * @return array{notification_type: string, title: string, message: string, resource_id: string}
     */
    final public function toArray(object $notifiable): array
    {
        return [
            'notification_type' => $this->notificationType(),
            'title' => $this->title(),
            'message' => $this->message(),
            'resource_id' => $this->resourceId(),
        ];
    }

    final public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Certify LMS '.$this->title())
            ->greeting('Certify LMS をご利用の皆様へ');

        foreach ($this->mailLines() as $line) {
            $mail->line($this->escapeMarkdownLink($line));
        }

        return $mail
            ->action('内容を確認する', $this->url())
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * メールのボタンから開く絶対 URL。受信者が開くリンクのため、操作したリクエストの Host は使わず、
     * APP_URL にルートのパスをつなげる。
     *
     * @throws UnexpectedValueException APP_URL が http(s) の絶対 URL でない(そのメールは送らない)
     */
    private function url(): string
    {
        $root = rtrim((string) config('app.url'), '/');
        $parts = parse_url($root);

        if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new UnexpectedValueException('APP_URL must be an absolute http(s) URL（APP_URL が不正です）');
        }

        return $root.route($this->routeName(), $this->resourceId(), false);
    }

    /** 改行や連続する空白をまとめ、長い文章は切り詰める */
    final protected function excerpt(string $text): string
    {
        return Str::limit(Str::squish($text), self::EXCERPT_WIDTH);
    }

    /**
     * メールの本文行は Markdown として解釈されるため、利用者の入力でリンクや画像を作れないようにする。
     * HTML はメールのテンプレート側でエスケープされる。
     */
    private function escapeMarkdownLink(string $line): string
    {
        return addcslashes($line, '\\[]');
    }
}
