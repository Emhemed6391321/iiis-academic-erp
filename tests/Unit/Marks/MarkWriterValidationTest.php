<?php

namespace Tests\Unit\Marks;

use App\Exceptions\Marks\InvalidMarkInput;
use App\Services\Marks\MarkInputValidator;
use PHPUnit\Framework\TestCase;

/** T029: pure validation of cell shape, limits and two decimals (no database, no framework). */
class MarkWriterValidationTest extends TestCase
{
    private function ok(array $cell): array
    {
        return (new MarkInputValidator)->normalise($cell);
    }

    private function code(array $cell): string
    {
        try {
            (new MarkInputValidator)->normalise($cell);
        } catch (InvalidMarkInput $e) {
            return $e->errorCode;
        }

        return 'none';
    }

    public function test_whole_numbers_are_stored_as_two_decimal_strings(): void
    {
        $this->assertSame(['status' => 'VALUE', 'value' => '37.00'], $this->ok(['value' => 37.0, 'expected_version' => 1]));
        $this->assertSame(['status' => 'VALUE', 'value' => '0.00'], $this->ok(['value' => 0, 'status' => 'VALUE', 'expected_version' => 1]));
        $this->assertSame(['status' => 'VALUE', 'value' => '12.00'], $this->ok(['value' => '12.00', 'expected_version' => 1]));
        $this->assertSame(['status' => 'EMPTY', 'value' => null], $this->ok(['value' => null, 'expected_version' => 1]));
        $this->assertSame(['status' => 'CHEATING', 'value' => null], $this->ok(['status' => 'CHEATING', 'expected_version' => 1]));
    }

    public function test_bad_shapes_are_rejected(): void
    {
        foreach ([-1, -0.01, 'abc', '', '1e3', '10.123', 10.125, 37.5, '12.3', '7.01', "7\n8", [], true, '1,5'] as $bad) {
            $this->assertSame('validation', $this->code(['value' => $bad, 'status' => 'VALUE', 'expected_version' => 1]), json_encode($bad));
        }
        $this->assertSame('validation', $this->code(['value' => 5, 'status' => 'ABSENT_EXCUSED', 'expected_version' => 1]));
        $this->assertSame('validation', $this->code(['value' => 5, 'status' => 'CHEATING', 'expected_version' => 1]));
        $this->assertSame('validation', $this->code(['status' => 'VALUE', 'expected_version' => 1]));
        $this->assertSame('validation', $this->code(['status' => 'NOPE', 'expected_version' => 1]));
        $this->assertSame('validation', $this->code(['value' => 5]), 'expected_version is mandatory');
        $this->assertSame('validation', $this->code(['value' => 5, 'expected_version' => 0]));
    }

    public function test_derived_keys_are_flagged(): void
    {
        $v = new MarkInputValidator;
        foreach (['total', 'percentage', 'grade', 'result'] as $key) {
            $this->assertSame('derived_field_rejected', $this->code(['value' => 5, 'expected_version' => 1, $key => 1]));
            $this->assertSame([$key], $v->derivedKeys([$key => 'x', 'cells' => []]));
        }
        $this->assertSame([], $v->derivedKeys(['batch_uuid' => 'x', 'cells' => []]));
    }

    public function test_the_maximum_is_inclusive_and_named_in_the_message(): void
    {
        $v = new MarkInputValidator;
        $v->assertWithinMax('80.00', '80.00');
        $v->assertWithinMax('5.00', null, false); // imported history carries no limit
        try {
            $v->assertWithinMax('5.00', null);
            $this->fail('a cell without a rule must refuse a value');
        } catch (InvalidMarkInput $e) {
            $this->assertStringContainsString('لا توجد قاعدة', $e->getMessage());
        }
        try {
            $v->assertWithinMax('80.01', '80.00');
            $this->fail('limit_exceeded expected');
        } catch (InvalidMarkInput $e) {
            $this->assertSame('limit_exceeded', $e->errorCode);
            $this->assertStringContainsString('80', $e->getMessage());
        }
    }
}
