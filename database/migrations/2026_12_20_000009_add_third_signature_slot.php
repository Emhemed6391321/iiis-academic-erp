<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 / decision K-12: the documents that need THREE signatures (FR-003: the diploma general transcript and the diploma
 * pass statement) get a third slot `third_signatory`. Additive and guarded, in the spirit of 2026_12_20_000003:
 *  - the directory row is created only when missing (a slot already edited on the server is never touched);
 *  - the slot key is appended to document_types.requires_signatories and to the PUBLISHED template's signature_slots only when absent;
 *  - nothing is removed or reordered; the title and the printed name are entered by the client in the signatories settings (placeholders here).
 * Issued documents are unaffected: they keep their own immutable snapshot of the template and signatories.
 */
return new class extends Migration
{
    private const SLOT = 'third_signatory';

    /** @var array<string, array{0:string,1:string,2:string}> document type code => [document_code, slot label, proposed title] */
    private const TARGETS = [
        'DIPLOMA_GENERAL_TRANSCRIPT' => ['diploma_general_transcript', 'الموقّع الثالث / مدير الإدارة العامة للمعاهد الدينية', 'مدير الإدارة العامة للمعاهد الدينية'],
        'DIPLOMA_PASS_STATEMENT' => ['diploma_pass_statement', 'الموقّع الثالث / مدير الإدارة العامة للمعاهد الدينية', 'مدير الإدارة العامة للمعاهد الدينية'],
    ];

    public function up(): void
    {
        if (Schema::hasTable('official_document_signatories')) {
            $now = now();
            $hasVisibility = Schema::hasColumn('official_document_signatories', 'show_name');
            foreach (self::TARGETS as [$docCode, $label, $title]) {
                if (DB::table('official_document_signatories')->where('document_code', $docCode)->where('slot_key', self::SLOT)->exists()) {
                    continue;
                }
                DB::table('official_document_signatories')->insert(array_merge([
                    'document_code' => $docCode, 'slot_key' => self::SLOT, 'slot_label' => $label,
                    'job_position_id' => null, 'user_id' => null, 'custom_title_override' => $title,
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ], $hasVisibility ? ['show_name' => true, 'show_title' => true] : []));
            }
        }

        if (! Schema::hasTable('document_types')) {
            return;
        }
        foreach (array_keys(self::TARGETS) as $typeCode) {
            $type = DB::table('document_types')->where('code', $typeCode)->first();
            if ($type === null) {
                continue;
            }
            $required = (array) json_decode((string) $type->requires_signatories, true);
            if (! in_array(self::SLOT, $required, true)) {
                $required[] = self::SLOT;
                DB::table('document_types')->where('id', $type->id)->update(['requires_signatories' => json_encode(array_values($required)), 'updated_at' => now()]);
            }
            if (! Schema::hasTable('document_templates')) {
                continue;
            }
            foreach (DB::table('document_templates')->where('document_type_id', $type->id)->where('status', 'PUBLISHED')->get() as $template) {
                $config = (array) json_decode((string) $template->config, true);
                $slots = (array) ($config['signature_slots'] ?? []);
                if (in_array(self::SLOT, array_column($slots, 'slot_key'), true) || count($slots) >= 4) {
                    continue;
                }
                $slots[] = ['slot_key' => self::SLOT, 'required' => true];
                $config['signature_slots'] = $slots;
                DB::table('document_templates')->where('id', $template->id)->update(['config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // The slot is data that people edit and that issued documents may already reference through their snapshots; a rollback removes nothing.
    }
};
