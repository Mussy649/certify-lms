<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests\QaThread;

use App\Http\Requests\QaThread\UpdateRequest;
use App\Models\Certification;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Http\Requests\ResolvesFormRequest;

class UpdateRequestTest extends TestCase
{
    use RefreshDatabase, ResolvesFormRequest;

    public function test_validated_data_contains_only_title_and_body(): void
    {
        $thread = QaThread::factory()->create();
        $valid = ['title' => str_repeat('a', 200), 'body' => str_repeat('a', 5000)];
        $injected = [
            'certification_id' => Certification::factory()->published()->create()->id,
            'user_id' => User::factory()->create()->id,
            'status' => 'resolved',
            'resolved_at' => '2026-01-01',
        ];

        $request = $this->resolveRequest(UpdateRequest::class, $thread->user, $valid + $injected, ['thread' => $thread]);

        $this->assertSame($valid, $request->validated());
    }

    #[DataProvider('invalidInputs')]
    public function test_rejects_invalid_input(string $field, mixed $value): void
    {
        $thread = QaThread::factory()->create();
        $data = [$field => $value] + ['title' => 'title', 'body' => 'body'];

        try {
            $this->resolveRequest(UpdateRequest::class, $thread->user, $data, ['thread' => $thread]);
            $this->fail("{$field} の検証が通過しました。");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public static function invalidInputs(): array
    {
        return [
            'title empty' => ['title', ''],
            'title too long' => ['title', str_repeat('a', 201)],
            'body empty' => ['body', ''],
            'body too long' => ['body', str_repeat('a', 5001)],
        ];
    }

    public function test_other_student_is_not_authorized(): void
    {
        $thread = QaThread::factory()->create();

        $this->expectException(AuthorizationException::class);

        $this->resolveRequest(UpdateRequest::class, User::factory()->student()->create(), [], ['thread' => $thread]);
    }
}
