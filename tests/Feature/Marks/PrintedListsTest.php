<?php

namespace Tests\Feature\Marks;

use Illuminate\Support\Facades\DB;

/** Plan item 20: printable candidates list and secret-numbers list (seat order, branch isolated, committee-only secrets, audited). */
class PrintedListsTest extends MarksTestCase
{
    use BuildsSeats;
    use BuildsSheets;

    private const CODE = 'QX7391';

    private function candidatesUrl(array $q = []): string
    {
        return '/api/v1/marks/seats/candidates-sheet?' . http_build_query($q + ['year' => $this->yearId, 'level' => $this->level(1)->id]);
    }

    private function secretUrl(array $q = []): string
    {
        return '/api/v1/marks/confidential/sheet?' . http_build_query($q + ['year' => $this->yearId]);
    }

    private function printAudit(string $sheet): int
    {
        return DB::table('system_audit_trails')->where('event_type', 'DOCUMENT_SHEET_PRINTED')->where('new_values', 'like', "%{$sheet}%")->count();
    }

    /** @isolates GET api/v1/marks/seats/candidates-sheet */
    public function test_the_candidates_list_shows_seat_name_number_and_type_in_seat_order_and_is_branch_isolated(): void
    {
        $this->seatWorld();
        $b = $this->named($this->branchA, 'بكر');
        $a = $this->named($this->branchA, 'أحمد');
        $other = $this->named($this->branchB, 'ياسر');
        $this->generateSeats($this->branchUser('branch_manager'))->assertOk();
        $this->generateSeats($this->branchUser('branch_manager', $this->branchB))->assertOk();

        $manager = $this->branchUser('branch_manager');
        $html = $this->actingAs($manager)->get($this->candidatesUrl())->assertOk()->getContent();
        foreach (['قائمة المرشحين', 'رقم الجلوس', 'صفة القيد', 'أحمد', 'بكر', $this->seatOf($a), $this->seatOf($b)] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertLessThan(strpos($html, 'بكر'), strpos($html, 'أحمد'), 'seat order');
        $this->assertStringNotContainsString('ياسر', $html);
        $this->assertStringNotContainsString($this->seatOf($other), $html);
        $this->assertSame(1, $this->printAudit('CANDIDATES_LIST'));

        $this->actingAs($manager)->getJson($this->candidatesUrl(['branch_id' => $this->branchB->id]))->assertStatus(403);
        $this->assertSame(1, $this->printAudit('CANDIDATES_LIST'));
    }

    public function test_the_candidates_list_is_refused_without_a_seat_permission(): void
    {
        $this->seatWorld();
        $this->named($this->branchA, 'أحمد');
        $this->actingAs($this->userWithRole('hq_exams_director'))->getJson($this->candidatesUrl())->assertStatus(403);
        $this->actingAs($this->userWithRole('hq_it_office'))->getJson($this->candidatesUrl())->assertStatus(403);
    }

    /** @isolates GET api/v1/marks/confidential/sheet */
    public function test_the_secret_list_pairs_seat_with_secret_for_the_committee_only_and_audits_without_values(): void
    {
        $this->seatWorld();
        $a = $this->named($this->branchA, 'أحمد', 3);
        $b = $this->named($this->branchB, 'أمين', 3);
        $hq = $this->hqDirector();
        $this->actingAs($hq)->postJson('/api/v1/marks/seats/generate-central', ['year' => $this->yearId])->assertOk();
        $this->actingAs($hq)->putJson("/api/v1/marks/confidential/{$a->id}", ['code' => self::CODE])->assertOk();

        $html = $this->actingAs($hq)->get($this->secretUrl())->assertOk()->getContent();
        foreach (['قائمة الأرقام السرية', 'الرقم السري', $this->seatOf($a, 'CENTRAL'), $this->seatOf($b, 'CENTRAL'), self::CODE] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('أحمد', $html, 'no names on the secret list');

        $only = $this->actingAs($hq)->get($this->secretUrl(['branch_id' => $this->branchB->id]))->assertOk()->getContent();
        $this->assertStringContainsString($this->seatOf($b, 'CENTRAL'), $only);
        $this->assertStringNotContainsString(self::CODE, $only);
        $this->assertStringNotContainsString($this->seatOf($a, 'CENTRAL'), $only);

        $this->assertSame(2, $this->printAudit('SECRET_NUMBERS_LIST'));
        $this->assertSame(0, DB::table('system_audit_trails')->where('new_values', 'like', '%' . self::CODE . '%')->where('event_type', 'DOCUMENT_SHEET_PRINTED')->count());

        foreach ([$this->branchUser('branch_manager'), $this->branchUser('branch_exams_officer'), $this->userWithRole('hq_exams_director'), $this->userWithRole('hq_it_office')] as $user) {
            $res = $this->actingAs($user)->get($this->secretUrl());
            $res->assertStatus(403);
            $this->assertStringNotContainsString(self::CODE, $res->getContent());
        }
        $this->assertSame(2, $this->printAudit('SECRET_NUMBERS_LIST'), 'refused opens are not recorded as printed');
    }

    public function test_the_seats_screen_shows_the_print_buttons_by_permission(): void
    {
        $this->seatWorld();
        $branch = $this->actingAs($this->branchUser('branch_manager'))->get('/marks/seats')->assertOk()->getContent();
        $this->assertStringContainsString('id="print-candidates"', $branch);
        $this->assertStringContainsString('قائمة المرشحين', $branch);
        $this->assertStringContainsString('/api/v1/marks/seats/candidates-sheet?', $branch);
        $this->assertStringNotContainsString('id="print-secret"', $branch);
        $this->assertStringNotContainsString('قائمة الأرقام السرية', $branch);

        $hq = $this->actingAs($this->hqDirector())->get('/marks/seats')->assertOk()->getContent();
        $this->assertStringContainsString('id="print-candidates"', $hq);
        $this->assertStringContainsString('id="print-secret"', $hq);
        $this->assertStringContainsString('قائمة الأرقام السرية', $hq);
        $this->assertStringContainsString('/api/v1/marks/confidential/sheet?', $hq);
    }
}
