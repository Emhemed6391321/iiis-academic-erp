<?php

namespace Tests\Feature\Marks;

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * T083: a marks audit row that is edited or removed behind the application's back breaks the hash chain, and
 * `php artisan audit:verify-chain` says so (every simulated case); audit rows do not depend on marks (no cascade).
 */
class AuditChainTamperTest extends MarksTestCase
{
    use BuildsCentralSheets;
    use BuildsSheets;
    use BuildsUnlockRequests;

    /** A sheet that has been entered, approved, unlocked, edited and re-approved: every marks event type is in the chain. */
    private function busyHistory(): void
    {
        $sheet = $this->lockedSheet('S2_EXAM');
        [$cell] = $this->cells($sheet);
        $this->openCell($cell);
        $this->saveCell($sheet, $cell, 25)->assertOk();
        $this->reapprove($sheet)->assertOk();
    }

    private function raw(callable $fn): void
    {
        app(AppendOnlyGuard::class)->suspended($fn, 'test tamper');
    }

    /** @return array{0:int,1:string} exit code and output */
    private function verify(): array
    {
        $code = Artisan::call('audit:verify-chain');

        return [$code, Artisan::output()];
    }

    public function test_the_untouched_marks_history_verifies(): void
    {
        $this->busyHistory();

        [$code, $out] = $this->verify();

        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('V2_BREAK', $out);
    }

    /** @return array<string, array{0:string,1:string,2:string}> */
    public static function tampers(): array
    {
        return [
            'new value of a mark' => ['MARK_CHANGED', 'new_values', '{"value":"99","status":"ENTERED"}'],
            'old value of a mark' => ['MARK_ENTERED', 'old_values', '{"value":"1","status":"ENTERED"}'],
            'reason of an unlock' => ['UNLOCK_REQUESTED', 'reason', 'سبب مختلف تماماً'],
            'approver of an unlock' => ['UNLOCK_APPROVED', 'approver_id', '999999'],
            'request number of a relock' => ['CELL_RELOCKED', 'request_no', 'UR-2031-000999'],
            'actor of a branch approval' => ['SHEET_BRANCH_APPROVED', 'user_id', 'ANOTHER_USER'],
            'event type' => ['SHEET_CENTRAL_APPROVED', 'event_type', 'SHEET_RETURNED'],
            'time of a re-approval' => ['SHEET_REAPPROVED', 'created_at', '2031-01-01 00:00:00'],
        ];
    }

    #[DataProvider('tampers')]
    public function test_editing_a_marks_audit_row_is_detected(string $event, string $column, string $value): void
    {
        $this->busyHistory();
        $id = (int) DB::table('system_audit_trails')->where('event_type', $event)->orderByDesc('id')->value('id');
        $this->assertGreaterThan(0, $id, "{$event} is in the history");

        if ($value === 'ANOTHER_USER') {
            $value = (string) DB::table('users')->where('id', '!=', (int) DB::table('system_audit_trails')->where('id', $id)->value('user_id'))->value('id');
        }
        $this->raw(fn () => DB::table('system_audit_trails')->where('id', $id)->update([$column => $value]));

        [$code, $out] = $this->verify();
        $this->assertSame(1, $code, "tampering {$column} of {$event} must fail the verification: {$out}");
        $this->assertStringContainsString('V2_BREAK', $out);
        $this->assertStringContainsString("id={$id}", $out);
    }

    public function test_deleting_a_marks_audit_row_is_detected(): void
    {
        $this->busyHistory();
        $id = (int) DB::table('system_audit_trails')->where('event_type', 'MARK_CHANGED')->value('id');

        $this->raw(fn () => DB::table('system_audit_trails')->where('id', $id)->delete());

        [$code, $out] = $this->verify();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('V2_BREAK', $out);
    }

    public function test_audit_rows_survive_deleting_and_unlocking_marks(): void
    {
        $this->busyHistory();
        $before = DB::table('system_audit_trails')->whereIn('event_type', ['MARK_ENTERED', 'MARK_CHANGED', 'UNLOCK_REQUESTED', 'UNLOCK_APPROVED', 'CELL_RELOCKED'])->count();
        $this->assertGreaterThan(0, $before);

        DB::table('marks')->update(['unlock_request_id' => null]);
        DB::table('unlock_requests')->delete();
        DB::table('marks')->delete();

        $this->assertSame(0, DB::table('marks')->count());
        $this->assertSame($before, DB::table('system_audit_trails')->whereIn('event_type', ['MARK_ENTERED', 'MARK_CHANGED', 'UNLOCK_REQUESTED', 'UNLOCK_APPROVED', 'CELL_RELOCKED'])->count(), 'no cascade into the ledger');
        [$code, $out] = $this->verify();
        $this->assertSame(0, $code, $out);
    }
}
