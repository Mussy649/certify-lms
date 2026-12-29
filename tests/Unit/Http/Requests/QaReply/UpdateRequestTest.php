<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests\QaReply;

use App\Http\Requests\QaReply\UpdateRequest;
use App\Models\QaReply;
use App\Models\QaThread;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Tests\Unit\Http\Requests\ResolvesFormRequest;

class UpdateRequestTest extends TestCase
{
    use RefreshDatabase, ResolvesFormRequest;

    public function test_author_can_update_only_body(): void
    {
        $reply = QaReply::factory()->create();
        $data = ['body' => 'updated', 'qa_thread_id' => (string) Str::ulid(), 'user_id' => (string) Str::ulid()];

        $request = $this->resolveRequest(UpdateRequest::class, $reply->user, $data, [
            'thread' => $reply->thread,
            'reply' => $reply,
        ]);

        $this->assertSame(['body' => 'updated'], $request->validated());
    }

    public function test_rejects_empty_body(): void
    {
        $reply = QaReply::factory()->create();

        $this->expectException(ValidationException::class);

        $this->resolveRequest(UpdateRequest::class, $reply->user, ['body' => ''], [
            'thread' => $reply->thread,
            'reply' => $reply,
        ]);
    }

    public function test_accepts_body_of_max_length(): void
    {
        $reply = QaReply::factory()->create();
        $body = str_repeat('あ', 5000);

        $request = $this->resolveRequest(UpdateRequest::class, $reply->user, ['body' => $body], [
            'thread' => $reply->thread,
            'reply' => $reply,
        ]);

        $this->assertSame($body, $request->validated('body'));
    }

    public function test_rejects_body_over_max_length(): void
    {
        $reply = QaReply::factory()->create();

        $this->expectException(ValidationException::class);

        $this->resolveRequest(UpdateRequest::class, $reply->user, ['body' => str_repeat('あ', 5001)], [
            'thread' => $reply->thread,
            'reply' => $reply,
        ]);
    }

    public function test_reply_of_another_thread_is_not_authorized(): void
    {
        $reply = QaReply::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->resolveRequest(UpdateRequest::class, $reply->user, ['body' => 'updated'], [
            'thread' => QaThread::factory()->create(),
            'reply' => $reply,
        ]);
    }
}
