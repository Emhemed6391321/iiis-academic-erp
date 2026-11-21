<?php

namespace Tests\Feature\Documents;

use App\Services\AdminSettingsService;
use App\Services\Documents\DocumentPayloadBuilder;
use App\Services\Documents\Exceptions\IssuanceBlocked;
use App\Services\Documents\IssuanceGate;
use Illuminate\Support\Facades\DB;

/** T010: printed signatories come from the server payload (AdminSettingsService::getSignatoriesFor), never from admin-only settings. */
class SignatoriesFromServerTest extends DocumentsTestCase
{
    private function slot(string $code, string $slot): object
    {
        return DB::table('official_document_signatories')->where('document_code', $code)->where('slot_key', $slot)->first();
    }

    private function fill(string $code): void
    {
        foreach (DB::table('official_document_signatories')->where('document_code', $code)->get() as $row) {
            DB::table('official_document_signatories')->where('id', $row->id)->update([
                'custom_title_override' => $row->custom_title_override ?: 'مسمى ' . $row->slot_key,
                'custom_name_override' => 'اسم ' . $row->slot_key,
            ]);
        }
    }

    public function test_the_name_priority_is_user_then_override_then_placement(): void
    {
        $user = $this->userWithRole('branch_manager', $this->branchA);
        $slot = $this->slot('conduct_cert', 'approved_by');

        DB::table('official_document_signatories')->where('id', $slot->id)->update(['user_id' => null, 'custom_name_override' => 'اسم من الإعدادات']);
        $this->assertSame('اسم من الإعدادات', AdminSettingsService::getSignatoriesFor('conduct_cert', $this->branchA->id)['approved_by']['name']);

        DB::table('official_document_signatories')->where('id', $slot->id)->update(['user_id' => $user->id]);
        $this->assertSame($user->name, AdminSettingsService::getSignatoriesFor('conduct_cert', $this->branchA->id)['approved_by']['name'], 'a named user wins over the override');

        DB::table('official_document_signatories')->where('id', $slot->id)->update(['user_id' => null, 'custom_name_override' => null]);
        $this->assertSame('', AdminSettingsService::getSignatoriesFor('conduct_cert', $this->branchA->id)['approved_by']['name'], 'nothing is invented');
    }

    public function test_the_override_respects_the_show_name_switch(): void
    {
        $slot = $this->slot('conduct_cert', 'approved_by');
        DB::table('official_document_signatories')->where('id', $slot->id)->update(['custom_name_override' => 'اسم', 'show_name' => false]);

        $this->assertSame('', AdminSettingsService::getSignatoriesFor('conduct_cert', $this->branchA->id)['approved_by']['name']);
    }

    public function test_a_non_admin_issuer_gets_the_signatories_in_the_payload_without_the_settings_endpoint(): void
    {
        $this->fill('conduct_cert');
        $enrollment = $this->enrollIn($this->branchA);
        $officer = $this->userWithRole('branch_exams_officer', $this->branchA);
        $this->assertFalse($officer->hasPermission('admin_settings.view'));
        $this->actingAs($officer)->getJson('/api/v1/admin/settings/all')->assertForbidden();

        $type = $this->docType('CONDUCT_CERTIFICATE');
        $template = $type->publishedTemplate($enrollment->academic_year_id);
        $payload = app(DocumentPayloadBuilder::class)->build($type, $template, $enrollment->student, $enrollment, now());

        $slots = array_column($payload['signatories'], 'slot_key');
        $this->assertSame(array_column($template->config['signature_slots'], 'slot_key'), $slots, 'the template decides the order');
        $first = $payload['signatories'][0];
        $this->assertSame(['slot_key', 'title', 'name', 'show_name', 'show_title', 'stamp'], array_keys($first));
        $this->assertSame('اسم ' . $first['slot_key'], $first['name']);
    }

    public function test_a_missing_required_slot_blocks_issuing_and_names_the_slot(): void
    {
        $this->fill('conduct_cert');
        $enrollment = $this->enrollIn($this->branchA);
        $officer = $this->userWithRole('branch_exams_officer', $this->branchA);
        $slot = $this->slot('conduct_cert', 'approved_by');
        DB::table('official_document_signatories')->where('id', $slot->id)->update(['custom_title_override' => null, 'job_position_id' => null]);

        try {
            app(IssuanceGate::class)->check($this->docType('CONDUCT_CERTIFICATE'), $enrollment->student, $enrollment, null, $officer);
            $this->fail('SIGNATORY_MISSING expected');
        } catch (IssuanceBlocked $e) {
            $this->assertSame('SIGNATORY_MISSING', $e->errorCode);
            $this->assertStringContainsString($slot->slot_label, $e->getMessage());
        }
    }

    public function test_a_complete_directory_passes_the_signatory_check(): void
    {
        $this->fill('conduct_cert');
        $enrollment = $this->enrollIn($this->branchA);
        $officer = $this->userWithRole('branch_exams_officer', $this->branchA);

        $result = app(IssuanceGate::class)->check($this->docType('CONDUCT_CERTIFICATE'), $enrollment->student, $enrollment, null, $officer);
        $this->assertNotNull($result->template);
        $this->assertCount(count($result->template->config['signature_slots']), $result->signatories);
    }
}
