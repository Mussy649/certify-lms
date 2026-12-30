<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\QaThreadStatus;
use Tests\TestCase;

class QaThreadStatusTest extends TestCase
{
    public function test_values_match_filter_parameters(): void
    {
        $this->assertSame('unresolved', QaThreadStatus::Open->value);
        $this->assertSame('resolved', QaThreadStatus::Resolved->value);
        $this->assertCount(2, QaThreadStatus::cases());
    }

    public function test_japanese_labels(): void
    {
        $this->assertSame('未解決', QaThreadStatus::Open->label());
        $this->assertSame('解決済', QaThreadStatus::Resolved->label());
    }

    public function test_from_string_value(): void
    {
        $this->assertSame(QaThreadStatus::Open, QaThreadStatus::from('unresolved'));
        $this->assertSame(QaThreadStatus::Resolved, QaThreadStatus::from('resolved'));
    }
}
