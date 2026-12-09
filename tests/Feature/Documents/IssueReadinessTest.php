<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentTemplate;
use Illuminate\Support\Facades\DB;

/** 2.17.8: the readiness card lists, before any student is picked, the document types that cannot be issued and why. */
class IssueReadinessTest extends PassFormTestCase
{
    private function typeOf(array $types, string $code): array
    {
        foreach ($types as $t) {
            if ($t['code'] === $code) {
                return $t;
            }
        }
        $this->fail("type {$code} missing from readiness");
    }

    public function test_a_filled_type_is_ready_and_an_empty_name_is_listed_by_slot(): void
    {
        $this->openModule();
        $types = $this->actingAs($this->issuer())->getJson('/api/v1/documents/readiness')->assertOk()->json('data.types');
        $this->assertTrue($this->typeOf($types, 'TRANSFER_PASS_FORM')['ready']);

        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')->update(['custom_name_override' => '', 'user_id' => null, 'job_position_id' => null]);
        $types = $this->actingAs($this->issuer())->getJson('/api/v1/documents/readiness')->assertOk()->json('data.types');
        $pass = $this->typeOf($types, 'TRANSFER_PASS_FORM');
        $this->assertFalse($pass['ready']);
        $this->assertSame(['approved_by'], array_column($pass['problems'], 'slot'));
        $this->assertSame('لا اسم لصاحب الصفة', $pass['problems'][0]['problem']);
        $this->assertNotContains('SEAT_NUMBERS_LIST', array_column($types, 'code'), 'print-only sheets are not issued documents');
    }

    public function test_the_issue_refusal_names_the_same_problem(): void
    {
        $this->openModule();
        $e = $this->approvedEnrollment();
        DB::table('official_document_signatories')->where('document_code', 'transfer_pass_form')->where('slot_key', 'approved_by')->update(['custom_name_override' => '', 'user_id' => null, 'job_position_id' => null]);

        $msg = $this->actingAs($this->issuer())->postJson('/api/v1/documents/issue', $this->body($e))->assertStatus(422)->json('message');
        $this->assertStringContainsString('لا اسم لصاحب الصفة', $msg);
    }

    public function test_a_type_without_a_published_template_is_listed(): void
    {
        $this->openModule();
        DocumentTemplate::query()->where('document_type_id', $this->docType('TRANSFER_PASS_FORM')->id)->update(['status' => DocumentTemplate::STATUS_RETIRED]);

        $types = $this->actingAs($this->issuer())->getJson('/api/v1/documents/readiness')->assertOk()->json('data.types');
        $this->assertSame('لا يوجد قالب منشور', $this->typeOf($types, 'TRANSFER_PASS_FORM')['problems'][0]['problem']);
    }

    public function test_a_branch_user_cannot_look_at_another_branch(): void
    {
        $this->openModule();
        $r = $this->actingAs($this->issuer())->getJson('/api/v1/documents/readiness?branch_id=' . $this->branchB->id)->assertOk();
        $this->assertSame($this->branchA->id, $r->json('data.branch_id'));
    }

    public function test_the_card_renders_for_an_issuer(): void
    {
        $this->openModule();
        $this->actingAs($this->issuer())->get('/')->assertOk()->assertSee('data-od-readiness', false)->assertSee('نواقص الإصدار');
    }
}
