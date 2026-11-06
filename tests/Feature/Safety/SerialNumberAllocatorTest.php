<?php

namespace Tests\Feature\Safety;

use App\Services\Safety\SerialNumberAllocator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SerialNumberAllocatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('t_serials', function ($t) {
            $t->id();
            $t->string('no', 30)->unique();
            $t->unsignedInteger('scope')->nullable();
            $t->unsignedInteger('seq')->nullable();
            $t->unique(['scope', 'seq']);
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('t_serials');
        parent::tearDown();
    }

    public function test_issue_generates_next_number_and_isolates_prefixes(): void
    {
        $a = app(SerialNumberAllocator::class);
        $ins = fn ($no) => DB::table('t_serials')->insert(['no' => $no]) ? $no : null;

        $this->assertSame('AD-2026-000001', $a->issue('t_serials', 'no', 'AD-2026-', 6, $ins));
        $this->assertSame('AD-2026-000002', $a->issue('t_serials', 'no', 'AD-2026-', 6, $ins));
        $this->assertSame('REQ-2026-000001', $a->issue('t_serials', 'no', 'REQ-2026-', 6, $ins));
    }

    public function test_issue_retries_on_collision_and_gives_up_with_clear_exception(): void
    {
        $a = app(SerialNumberAllocator::class);
        $calls = 0;
        $seen = [];
        $result = $a->issue('t_serials', 'no', 'X-', 3, function ($no) use (&$calls, &$seen) {
            $calls++;
            $seen[] = $no;
            if ($calls === 1) {
                // a competitor committed the same number after we read max(): simulate the unique violation
                DB::table('t_serials')->insert(['no' => $no]);
                DB::table('t_serials')->insert(['no' => $no]);
            }
            DB::table('t_serials')->insert(['no' => $no]);

            return $no;
        });
        $this->assertSame(2, $calls);
        $this->assertSame('X-001', $result); // first attempt rolled back entirely, retry re-read the max

        $tries = 0;
        try {
            $a->issue('t_serials', 'no', 'Y-', 3, function ($no) use (&$tries) {
                $tries++;
                throw new UniqueConstraintViolationException('sqlite', 'insert', [], new \Exception('dup'));
            }, 3);
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame(3, $tries);
            $this->assertStringContainsString('رقم تسلسلي', $e->getMessage());
        }
    }

    public function test_issue_int_uses_scoped_max_plus_one(): void
    {
        $a = app(SerialNumberAllocator::class);
        $scope = fn (int $s) => fn () => DB::table('t_serials')->where('scope', $s);
        $ins = fn (int $s) => function ($n) use ($s) {
            DB::table('t_serials')->insert(['no' => "S{$s}-{$n}", 'scope' => $s, 'seq' => $n]);

            return $n;
        };

        $this->assertSame(1, $a->issueInt($scope(1), 'seq', $ins(1)));
        $this->assertSame(2, $a->issueInt($scope(1), 'seq', $ins(1)));
        $this->assertSame(1, $a->issueInt($scope(2), 'seq', $ins(2)));
    }

    public function test_with_retry_only_retries_unique_violations(): void
    {
        $a = app(SerialNumberAllocator::class);

        $n = 0;
        $this->assertSame('ok', $a->withRetry(function () use (&$n) {
            if (++$n < 3) {
                throw new UniqueConstraintViolationException('sqlite', 'insert', [], new \Exception('dup'));
            }

            return 'ok';
        }));
        $this->assertSame(3, $n);

        $m = 0;
        try {
            $a->withRetry(function () use (&$m) {
                $m++;
                throw new \LogicException('other');
            });
            $this->fail('expected LogicException');
        } catch (\LogicException) {
            $this->assertSame(1, $m);
        }
    }

    public function test_no_row_locks_are_used(): void
    {
        $src = file_get_contents(app_path('Services/Safety/SerialNumberAllocator.php'));
        $this->assertStringNotContainsString('lockForUpdate(', $src);
        $this->assertStringNotContainsString('sharedLock(', $src);
    }
}
