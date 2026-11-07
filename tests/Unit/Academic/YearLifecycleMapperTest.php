<?php

namespace Tests\Unit\Academic;

use App\Services\Academic\YearLifecycleMapper;
use PHPUnit\Framework\TestCase;

/** T033 (pure part) / research R6: legacy flags -> lifecycle conversion table, labels and Hijri proposal. */
class YearLifecycleMapperTest extends TestCase
{
    public function test_current_unlocked_year_becomes_active(): void
    {
        $r = YearLifecycleMapper::fromLegacy(isCurrent: true, isLocked: false, status: 'ACTIVE');
        $this->assertSame('ACTIVE', $r['lifecycle']);
        $this->assertSame([], $r['issues']);
    }

    public function test_locked_or_archived_years_become_closed(): void
    {
        $this->assertSame('CLOSED', YearLifecycleMapper::fromLegacy(false, true, 'LOCKED')['lifecycle']);
        $this->assertSame('CLOSED', YearLifecycleMapper::fromLegacy(false, false, 'ARCHIVED')['lifecycle']);
    }

    public function test_draft_becomes_draft(): void
    {
        $this->assertSame('DRAFT', YearLifecycleMapper::fromLegacy(false, false, 'DRAFT')['lifecycle']);
        $this->assertSame('DRAFT', YearLifecycleMapper::fromLegacy(false, false, null)['lifecycle']);
    }

    public function test_status_active_without_current_flag_is_draft_with_ambiguity_issue(): void
    {
        $r = YearLifecycleMapper::fromLegacy(isCurrent: false, isLocked: false, status: 'ACTIVE');
        $this->assertSame('DRAFT', $r['lifecycle']);
        $this->assertSame(['AMBIGUOUS_YEAR_STATE'], $r['issues']);
    }

    public function test_mirror_columns_follow_lifecycle(): void
    {
        $this->assertSame(['is_current' => 1, 'is_locked' => 0, 'status' => 'ACTIVE'], YearLifecycleMapper::mirror('ACTIVE'));
        $this->assertSame(['is_current' => 0, 'is_locked' => 1, 'status' => 'LOCKED'], YearLifecycleMapper::mirror('CLOSED'));
        $this->assertSame(['is_current' => 0, 'is_locked' => 0, 'status' => 'DRAFT'], YearLifecycleMapper::mirror('DRAFT'));
    }

    public function test_gregorian_label_is_taken_from_code_or_name_only_when_consecutive(): void
    {
        $this->assertSame('2026-2027', YearLifecycleMapper::labelFromCodeOrName('2026-2027', '1448هـ الموافق 2026/2027م'));
        $this->assertSame('2017-2018', YearLifecycleMapper::labelFromCodeOrName('27', '2017-2018'));
        $this->assertNull(YearLifecycleMapper::labelFromCodeOrName('27', '2027-2026'), 'junk id 4: reversed years are invalid');
        $this->assertNull(YearLifecycleMapper::labelFromCodeOrName('2019-2021', null), 'not consecutive');
    }

    public function test_hijri_proposal_is_start_year_minus_578(): void
    {
        $this->assertSame('1437-1438', YearLifecycleMapper::hijriProposal('2015-2016'));
        $this->assertSame('1440-1441', YearLifecycleMapper::hijriProposal('2018-2019'));
        $this->assertSame('1448-1449', YearLifecycleMapper::hijriProposal('2026-2027'));
    }
}
