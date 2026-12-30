<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests\QaThread;

use App\Http\Requests\QaThread\StoreRequest;
use App\Models\Certification;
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

    public function test_accepts_max_length_and_drops_server_side_attributes(): void
    {
        $valid = [
            'certification_id' => Certification::factory()->published()->create()->id,
            'title' => str_repeat('あ', 200),
            'body' => str_repeat('あ', 5000),
        ];
        $injected = ['user_id' => (string) Str::ulid(), 'status' => 'resolved', 'resolved_at' => '2026-01-01'];

        $request = $this->resolveRequest(StoreRequest::class, User::factory()->student()->create(), $valid + $injected);

        $this->assertSame($valid, $request->validated());
    }

    #[DataProvider('invalidInputs')]
    public function test_rejects_invalid_input(string $field, mixed $value): void
    {
        $data = [
            'certification_id' => Certification::factory()->published()->create()->id,
            'title' => 'title',
            'body' => 'body',
        ];

        $this->assertInvalid([$field => $value] + $data, $field);
    }

    public static function invalidInputs(): array
    {
        return [
            'certification missing' => ['certification_id', null],
            'certification malformed' => ['certification_id', 'not-a-ulid'],
            'certification not found' => ['certification_id', (string) Str::ulid()],
            'title empty' => ['title', ''],
            'title not string' => ['title', ['a']],
            'title too long' => ['title', str_repeat('a', 201)],
            'body empty' => ['body', ''],
            'body not string' => ['body', ['a']],
            'body too long' => ['body', str_repeat('a', 5001)],
        ];
    }

    #[DataProvider('unpublishedStates')]
    public function test_rejects_unpublished_certification(string $state): void
    {
        $this->assertInvalid([
            'certification_id' => Certification::factory()->{$state}()->create()->id,
            'title' => 'title',
            'body' => 'body',
        ], 'certification_id');
    }

    public static function unpublishedStates(): array
    {
        return ['draft' => ['draft'], 'archived' => ['archived']];
    }

    public function test_coach_is_not_authorized(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->resolveRequest(StoreRequest::class, User::factory()->coach()->create(), []);
    }

    private function assertInvalid(array $data, string $field): void
    {
        try {
            $this->resolveRequest(StoreRequest::class, User::factory()->student()->create(), $data);
            $this->fail("{$field} の検証が通過しました。");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }
}
