<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 / research R6: (1) official_document_signatories.custom_name_override, for signatories who are not system users
 * (the minister, the department head); (2) the signature slots of the new document codes, created only when missing
 * (firstOrCreate semantics: a slot edited on the server is never changed). Titles are PROPOSED defaults, editable in the
 * signatories settings (decision C-18).
 */
return new class extends Migration
{
    /** @var array<string, array<int, array{0:string,1:string,2:string}>> document_code => [slot_key, slot_label, default title] */
    private const SLOTS = [
        'transfer_general_transcript' => [
            ['prepared_by', 'إعداد / رئيس قسم الدراسة والامتحانات', 'رئيس قسم الدراسة والامتحانات'],
            ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
            ['central_approved_by', 'الاعتماد المركزي / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
        ],
        'transfer_pass_form' => [
            ['prepared_by', 'إعداد / رئيس قسم الدراسة والامتحانات', 'رئيس قسم الدراسة والامتحانات'],
            ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ],
        'student_id_letter' => [
            ['prepared_by', 'مسجل شؤون الطلاب', 'مسجل شؤون الطلاب'],
            ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ],
        'seat_numbers_list' => [
            ['prepared_by', 'إعداد / رئيس قسم الدراسة والامتحانات', 'رئيس قسم الدراسة والامتحانات'],
            ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ],
        'mark_sheet' => [
            ['prepared_by', 'إعداد / رئيس قسم الدراسة والامتحانات', 'رئيس قسم الدراسة والامتحانات'],
            ['approved_by', 'يعتمد / مدير المعهد', 'مدير المعهد'],
        ],
        'diploma_general_transcript' => [
            ['prepared_by', 'إعداد / رئيس وحدة الوثائق', 'رئيس وحدة الوثائق'],
            ['approved_by', 'يعتمد / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
        ],
        'diploma_pass_statement' => [
            ['prepared_by', 'إعداد / رئيس وحدة الوثائق', 'رئيس وحدة الوثائق'],
            ['approved_by', 'يعتمد / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
        ],
        'diploma_pass_form' => [
            ['prepared_by', 'إعداد / رئيس وحدة الوثائق', 'رئيس وحدة الوثائق'],
            ['approved_by', 'يعتمد / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
        ],
        'grade3_pass_statement' => [
            ['prepared_by', 'إعداد / رئيس وحدة الوثائق', 'رئيس وحدة الوثائق'],
            ['approved_by', 'يعتمد / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
        ],
        'grade3_transcript' => [
            ['prepared_by', 'إعداد / رئيس وحدة الوثائق', 'رئيس وحدة الوثائق'],
            ['approved_by', 'يعتمد / مدير مكتب الدراسة والامتحانات', 'مدير مكتب الدراسة والامتحانات'],
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('official_document_signatories')) {
            return;
        }

        if (! Schema::hasColumn('official_document_signatories', 'custom_name_override')) {
            Schema::table('official_document_signatories', function (Blueprint $table): void {
                $table->string('custom_name_override', 150)->nullable();
            });
        }

        $now = now();
        $hasVisibility = Schema::hasColumn('official_document_signatories', 'show_name');
        foreach (self::SLOTS as $code => $slots) {
            foreach ($slots as [$slotKey, $label, $title]) {
                if (DB::table('official_document_signatories')->where('document_code', $code)->where('slot_key', $slotKey)->exists()) {
                    continue;
                }
                DB::table('official_document_signatories')->insert(array_merge([
                    'document_code' => $code, 'slot_key' => $slotKey, 'slot_label' => $label,
                    'job_position_id' => null, 'user_id' => null, 'custom_title_override' => $title,
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ], $hasVisibility ? ['show_name' => true, 'show_title' => true] : []));
            }
        }
    }

    public function down(): void
    {
        // The override column and the seeded slots are data that people edit; a rollback removes nothing.
    }
};
