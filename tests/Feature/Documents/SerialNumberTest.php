<?php

namespace Tests\Feature\Documents;

use App\Models\IssuedDocument;
use App\Services\Documents\DocumentSerialAssigner;
use App\Services\Safety\SerialNumberAllocator;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

/** T009: sequential per (type, serial year), independent counters, retry on a unique collision, a VOID number is never reused. */
class SerialNumberTest extends DocumentsTestCase
{
    private function allocate(string $typeCode, int $year, ?string $attempt = null): IssuedDocument
    {
        $issuer = $this->superAdmin();
        $student = $this->enrollStudent($this->branchA);

        return app(DocumentSerialAssigner::class)->allocate($this->docType($typeCode), $year, $this->rowAttributes($student, $issuer));
    }

    public function test_numbers_are_sequential_within_a_type_and_year_and_the_label_is_built(): void
    {
        $a = $this->allocate('DIPLOMA_PASS_STATEMENT', 2026);
        $b = $this->allocate('DIPLOMA_PASS_STATEMENT', 2026);

        $this->assertSame([1, 2], [$a->serial_no, $b->serial_no]);
        $this->assertSame('DPS-2026-00001', $a->serial_label);
        $this->assertSame('DPS-2026-00002', $b->serial_label);
        $this->assertSame(IssuedDocument::STATUS_ISSUING, $a->status);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $a->document_uuid);
        $this->assertSame(2026, $a->serial_year);
    }

    public function test_each_type_and_each_year_has_its_own_counter(): void
    {
        $this->allocate('DIPLOMA_PASS_STATEMENT', 2026);
        $this->allocate('DIPLOMA_PASS_STATEMENT', 2026);

        $this->assertSame(1, $this->allocate('DIPLOMA_PASS_FORM', 2026)->serial_no, 'Q-006a: pass statement and pass form are separate series');
        $this->assertSame(1, $this->allocate('DIPLOMA_PASS_STATEMENT', 2027)->serial_no);
        $this->assertSame(3, $this->allocate('DIPLOMA_PASS_STATEMENT', 2026)->serial_no);
    }

    public function test_a_unique_collision_is_retried_and_succeeds(): void
    {
        $this->allocate('DIPLOMA_PASS_STATEMENT', 2026); // takes serial 1
        $reads = 0;

        $this->partialMock(SerialNumberAllocator::class, function (MockInterface $mock) use (&$reads) {
            $real = new SerialNumberAllocator;
            $mock->shouldReceive('issueInt')->atLeast()->once()->andReturnUsing(
                function ($scopedQuery, $column, $insert, $attempts = 5) use ($real, &$reads) {
                    return $real->issueInt(function () use ($scopedQuery, &$reads) {
                        // a concurrent writer already took the number: the first read is stale (sees nothing)
                        return ++$reads === 1 ? new class { public function max(string $c): int { return 0; } } : $scopedQuery();
                    }, $column, $insert, $attempts);
                }
            );
        });

        $second = $this->allocate('DIPLOMA_PASS_STATEMENT', 2026);
        $this->assertSame(2, $reads, 'one stale read, one retry');
        $this->assertSame(2, $second->serial_no);
        $this->assertSame(2, DB::table('issued_documents')->count());
    }

    public function test_a_void_number_is_never_reused(): void
    {
        $first = $this->allocate('DIPLOMA_PASS_STATEMENT', 2026);
        $first->forceFill(['status' => IssuedDocument::STATUS_VOID])->save();

        $next = $this->allocate('DIPLOMA_PASS_STATEMENT', 2026);
        $this->assertSame(2, $next->serial_no);
        $this->assertSame(1, DB::table('issued_documents')->where('serial_no', 1)->count(), 'the void row stays visible');
    }

    public function test_the_assigner_uses_the_001_allocator_and_no_row_lock(): void
    {
        $source = file_get_contents(app_path('Services/Documents/DocumentSerialAssigner.php'));
        $this->assertStringNotContainsString('lockForUpdate', $source);
        $this->assertStringNotContainsString('sharedLock', $source);
        $this->assertStringContainsString('issueInt', $source);
    }
}
