<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests;

use App\Http\Requests\QaReply;
use App\Http\Requests\QaThread;
use App\Models\Certification;
use App\Models\QaReply as QaReplyModel;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 質問 / 回答の投稿・編集の 4 経路で、本文の改行が LF に統一されてから検証されることを確認する。
 */
class QaBodyLineEndingsTest extends TestCase
{
    use RefreshDatabase, ResolvesFormRequest;

    public static function requests(): array
    {
        return [
            'thread store' => [QaThread\StoreRequest::class],
            'thread update' => [QaThread\UpdateRequest::class],
            'reply store' => [QaReply\StoreRequest::class],
            'reply update' => [QaReply\UpdateRequest::class],
        ];
    }

    #[DataProvider('requests')]
    public function test_counts_each_line_break_as_one_character(string $class): void
    {
        $text = str_repeat('あ', 4999);

        foreach (["\n", "\r\n", "\r"] as $lineBreak) {
            $request = $this->submit($class, $text.$lineBreak);

            $this->assertSame($text."\n", $request->validated('body'));
        }
    }

    #[DataProvider('requests')]
    public function test_rejects_body_over_limit_after_normalization(string $class): void
    {
        $this->assertBodyRejected($class, str_repeat('あ', 5000)."\r\n");
    }

    #[DataProvider('requests')]
    public function test_keeps_consecutive_line_breaks_and_spaces(string $class): void
    {
        $request = $this->submit($class, "a  b\r\n\r\n\r c\n\n\rd");

        $this->assertSame("a  b\n\n\n c\n\n\nd", $request->validated('body'));
    }

    #[DataProvider('requests')]
    public function test_leaves_non_string_body_to_validation(string $class): void
    {
        foreach ([["a\r\n"], 123, null] as $body) {
            $this->assertBodyRejected($class, $body);
        }
    }

    private function assertBodyRejected(string $class, mixed $body): void
    {
        try {
            $this->submit($class, $body);
            $this->fail('body の検証が通過しました。');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('body', $e->errors());
        }
    }

    /**
     * @param class-string<FormRequest> $class
     */
    private function submit(string $class, mixed $body): FormRequest
    {
        $reply = QaReplyModel::factory()->create();
        $thread = $reply->thread;
        $data = ['body' => $body];

        return match ($class) {
            QaThread\StoreRequest::class => $this->resolveRequest($class, User::factory()->student()->create(), $data + [
                'certification_id' => Certification::factory()->published()->create()->id,
                'title' => 'title',
            ]),
            QaThread\UpdateRequest::class => $this->resolveRequest($class, $thread->user, $data + ['title' => 'title'], ['thread' => $thread]),
            QaReply\StoreRequest::class => $this->resolveRequest($class, $reply->user, $data, ['thread' => $thread]),
            QaReply\UpdateRequest::class => $this->resolveRequest($class, $reply->user, $data, ['thread' => $thread, 'reply' => $reply]),
        };
    }
}
