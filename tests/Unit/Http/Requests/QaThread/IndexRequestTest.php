<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests\QaThread;

use App\Http\Requests\QaThread\IndexRequest;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\Unit\Http\Requests\ResolvesFormRequest;

class IndexRequestTest extends TestCase
{
    use RefreshDatabase, ResolvesFormRequest;

    public function test_passes_with_empty_filters(): void
    {
        $request = $this->resolveRequest(IndexRequest::class, User::factory()->student()->create(), []);

        $this->assertSame(['keyword' => null, 'certification_id' => null, 'status' => null], $request->filters());
    }

    public function test_returns_valid_filters(): void
    {
        $filters = [
            'keyword' => str_repeat('あ', 100),
            'certification_id' => Certification::factory()->published()->create()->id,
            'status' => 'resolved',
        ];

        $request = $this->resolveRequest(IndexRequest::class, User::factory()->student()->create(), $filters);

        $this->assertSame($filters, $request->filters());
    }

    #[DataProvider('invalidInputs')]
    public function test_rejects_invalid_input(string $field, mixed $value): void
    {
        $admin = User::factory()->admin()->create();

        $this->assertInvalid($admin, [$field => $value], $field);
    }

    public static function invalidInputs(): array
    {
        return [
            'keyword too long' => ['keyword', str_repeat('a', 101)],
            'keyword not string' => ['keyword', ['a']],
            'malformed certification' => ['certification_id', 'not-a-ulid'],
            'missing certification' => ['certification_id', (string) Str::ulid()],
            'unknown status' => ['status', 'closed'],
            'page zero' => ['page', 0],
        ];
    }

    public function test_certification_filter_is_limited_to_viewable_range(): void
    {
        $student = User::factory()->student()->create();
        $coach = User::factory()->coach()->create();
        $admin = User::factory()->admin()->create();
        $draft = Certification::factory()->draft()->create();
        $assigned = Certification::factory()->published()->create();
        $unassigned = Certification::factory()->published()->create();
        CertificationCoachAssignment::factory()->create([
            'certification_id' => $assigned->id,
            'user_id' => $coach->id,
        ]);

        $this->assertInvalid($student, ['certification_id' => $draft->id], 'certification_id');
        $this->assertInvalid($coach, ['certification_id' => $unassigned->id], 'certification_id');

        foreach ([[$coach, $assigned], [$admin, $draft]] as [$user, $certification]) {
            $request = $this->resolveRequest(IndexRequest::class, $user, ['certification_id' => $certification->id]);
            $this->assertSame($certification->id, $request->filters()['certification_id']);
        }
    }

    public function test_graduated_student_is_not_authorized(): void
    {
        $this->expectException(AuthorizationException::class);

        $this->resolveRequest(IndexRequest::class, User::factory()->student()->graduated()->create(), []);
    }

    private function assertInvalid(User $user, array $data, string $field): void
    {
        try {
            $this->resolveRequest(IndexRequest::class, $user, $data);
            $this->fail("{$field} の検証が通過しました。");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }
}
