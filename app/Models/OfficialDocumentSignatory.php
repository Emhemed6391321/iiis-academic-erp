<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OfficialDocumentSignatory extends Model
{
    protected $fillable = [
        'document_code',
        'slot_key',
        'slot_label',
        'job_position_id',
        'user_id',
        'custom_title_override',
        'custom_name_override',
        'is_active',
        'show_name',
        'show_title',
    ];

    /** The Arabic name of each signature directory (the settings screen shows this, never the raw code). */
    public const DOCUMENT_LABELS = [
        'attendance_sheet' => 'كشف الحضور والانصراف',
        'warning_notice' => 'إشعار الحرمان / الإنذار',
        'enrollment_cert' => 'شهادة القيد والتعريف',
        'conduct_cert' => 'شهادة حسن السيرة والسلوك',
        'secret_report' => 'التقرير السري الشامل',
        'transfer_general_transcript' => 'الكشف العام لسنوات النقل',
        'transfer_pass_form' => 'استمارة نجاح سنوات النقل',
        'transfer_transcript' => 'بطاقة تقدير درجات سنوات النقل',
        'term_report_card' => 'بطاقة الفصل الدراسي الأول وبطاقتا الفترتين الأولى والثانية',
        'student_id_letter' => 'تعريف بطالب',
        'seat_numbers_list' => 'قائمة أرقام الجلوس',
        'mark_sheet' => 'كشف رصد الدرجات',
        'diploma_general_transcript' => 'الكشف العام للدبلوم',
        'diploma_pass_statement' => 'إفادة نجاح الدبلوم',
        'diploma_pass_form' => 'استمارة نجاح الدبلوم',
        'grade3_pass_statement' => 'إفادة نجاح الصف الثالث',
        'grade3_transcript' => 'كشف درجات الصف الثالث',
        'grade3_fail_form' => 'وثيقة رسوب (السنة الثالثة)',
        'grade_review_sheet' => 'كشف مراجعة الدرجات',
        'term_marks_sheet' => 'كشف درجات الفصل والفترات',
        'books_issue' => 'إذن صرف كتب مدرسية',
        'books_sheet' => 'كشوف مخزن الكتب المدرسية',
        'warehouse_sheet' => 'أذونات المخازن وكشوف الجرد',
        'year_results_sheet' => 'الكشف النهائي للعام الدراسي (الدور الأول والثاني)',
    ];

    protected $appends = ['document_label'];

    public function getDocumentLabelAttribute(): string
    {
        return self::DOCUMENT_LABELS[$this->document_code] ?? 'كشف الدرجات والشهادة';
    }

    protected $casts = [
        'is_active' => 'boolean',
        'show_name' => 'boolean',
        'show_title' => 'boolean',
    ];

    public function jobPosition(): BelongsTo
    {
        return $this->belongsTo(JobPosition::class, 'job_position_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
