<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * «منقطع» becomes the student's own status, and a branch can ask for it (request type DISCONTINUE).
 * Students whose newest year already says DISCONTINUED still read «مقيد نشط» or «إيقاف قيد» in their file: they are brought in line,
 * with the reason, the date and the user of that change copied to their history. Nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollment_status_requests', function (Blueprint $table) {
            $table->enum('request_type', ['PAUSE', 'RENEWAL', 'DISCONTINUE'])->comment('PAUSE=إيقاف, RENEWAL=تجديد, DISCONTINUE=انقطاع')->change();
            // SQLite rebuilds the table here and would drop the value checks of the columns that are not named
            foreach (['branch_status', 'hq_status', 'final_status'] as $column) {
                $table->enum($column, ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING')->change();
            }
        });

        $rows = DB::table('student_enrollments as e')->join('academic_years as y', 'y.id', '=', 'e.academic_year_id')->join('students as s', 's.id', '=', 'e.student_id')
            ->where('e.active_slot', 1)->where('e.annual_status', 'DISCONTINUED')->whereIn('s.academic_status', ['ENROLLED_ACTIVE', 'SUSPENDED'])
            ->whereNotExists(fn ($q) => $q->from('student_enrollments as n')->join('academic_years as ny', 'ny.id', '=', 'n.academic_year_id')
                ->whereColumn('n.student_id', 'e.student_id')->where('n.active_slot', 1)->whereColumn('ny.start_date', '>', 'y.start_date'))
            ->get(['e.id', 'e.student_id', 'e.status_changed_at', 's.academic_status']);

        foreach ($rows as $row) {
            $change = DB::table('enrollment_status_changes')->where('enrollment_id', $row->id)->where('to_status', 'DISCONTINUED')->orderByDesc('id')->first();
            $at = $change->created_at ?? $row->status_changed_at ?? now();
            DB::table('students')->where('id', $row->student_id)->update(['academic_status' => 'DISCONTINUED']);
            DB::table('student_status_history')->insert([
                'student_id' => $row->student_id, 'event_type' => 'DISCONTINUED', 'old_status' => $row->academic_status, 'new_status' => 'DISCONTINUED',
                'reason' => Str::after((string) ($change->reason ?? ''), 'تغيير يدوي من مكتب الدراسة والامتحانات: ') ?: 'القيد السنوي «منقطع».',
                'changed_by' => $change->changed_by ?? null, 'event_date' => $at, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // The status mirrors the year's enrollment, which this migration did not change.
    }
};
