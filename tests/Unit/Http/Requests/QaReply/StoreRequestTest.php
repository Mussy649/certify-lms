<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests\QaReply;

use App\Http\Requests\QaReply\StoreRequest;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Http\Requests\ResolvesFormRequest;

class StoreRequestTest extends TestCase
{
    use RefreshDatabase, ResolvesFormRequest;

    public function test_validated_data_contains_only_body(): void
    {
        $thread = QaThread::factory()->create();
        $data = [
            'body' => str_repeat('あ', 5000),
            'user_id' => (string) Str::ulid(),
            'qa_thread_id' => (string) Str::ulid(),
        ];

        $request = $this->resolveRequest(StoreRequest::class, User::factory()->student()->create(), $data, ['thread' => $thread]);

        $this->assertSame(['body' => $data['body']], $request->validated());
    }

    #[DataProvider('invalidBodies')]
    public function test_rejects_invalid_body(mixed $body): void
    {
        $thread = QaThread::factory()->create();

        try {
            $this->resolveRequest(StoreRequest::class, User::factory()->student()->create(), ['body' => $body], ['thread' => $thread]);
            $this->fail('body の検証が通過しました。');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('body', $e->errors());
        }
    }

    public static function invalidBodies(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'not string' => [['a']],
            'too long' => [str_repeat('a', 5001)],
        ];
    }

    public function test_admin_is_not_authorized(): void
    {
        $thread = QaThread::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->resolveRequest(StoreRequest::class, User::factory()->admin()->create(), [], ['thread' => $thread]);
    }
}
