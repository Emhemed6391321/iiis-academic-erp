<?php

use App\Services\Safety\SerialNumberAllocator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * كل طالب في حالة PENDING_HQ بلا طلب اعتماد يُدرج في مسار الاعتماد المركزي بطلب مناسب (002).
 *  - غير الليبي (OTHER): NON_LIBYAN_REGISTRATION، وغيره: LEGACY_REGISTRATION_REVIEW (السبب الأصلي غير معروف).
 *  - لا يتغير أي صف من الطلاب. الترحيل آمن للتكرار: من لديه طلب يُتخطى.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('students') || ! Schema::hasTable('administrative_requests')
            || ! Schema::hasColumn('administrative_requests', 'student_id') || ! Schema::hasColumn('administrative_requests', 'request_no')) {
            return;
        }

        $allocator = app(SerialNumberAllocator::class);
        $now = now();

        DB::table('students')->where('academic_status', 'PENDING_HQ')->orderBy('id')->chunkById(100, function ($students) use ($allocator, $now) {
            foreach ($students as $s) {
                if (DB::table('administrative_requests')->where('student_id', $s->id)->exists()) {
                    continue;
                }

                $type = $s->nationality_category === 'OTHER' ? 'NON_LIBYAN_REGISTRATION' : 'LEGACY_REGISTRATION_REVIEW';
                $name = trim(implode(' ', array_filter([$s->first_name, $s->father_name, $s->grandfather_name, $s->family_name])));
                $prefix = 'REQ-' . $now->format('Y') . '-';

                $allocator->issue('administrative_requests', 'request_no', $prefix, 6, function (string $requestNo) use ($s, $type, $name, $now) {
                    DB::table('administrative_requests')->insert([
                        'request_no' => $requestNo,
                        'request_type' => $type,
                        'status' => 'PENDING_HQ',
                        'branch_id' => $s->branch_id,
                        'requested_by' => null,
                        'subject_name' => mb_substr($name !== '' ? $name : 'طالب', 0, 150),
                        'national_id' => $s->national_id,
                        'passport_number' => $s->passport_number,
                        'administrative_number' => $s->administrative_number,
                        'student_id' => $s->id,
                        'justification' => 'ملف قائم قبل الإصدار 2.7.0 أُدرج في مسار الاعتماد المركزي',
                        'payload' => json_encode(['backfilled' => true]),
                        'workflow_managed' => false,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    return $requestNo;
                });
            }
        });
    }

    public function down(): void
    {
        // Backfilled requests are part of the audit trail: never removed by a rollback.
    }
};
