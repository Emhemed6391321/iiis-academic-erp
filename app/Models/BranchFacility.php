<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Traits\BelongsToBranch;

class BranchFacility extends Model
{
    use HasFactory, BelongsToBranch;

    public const CONDITIONS = ['ممتاز', 'جيد', 'يحتاج إلى صيانة', 'غير صالح'];

    /** Offered when the list is filled in; any other kind can be typed. */
    public const KINDS = ['قاعات دراسية', 'مكاتب إدارية', 'معامل', 'مكتبة', 'مصلى', 'دورات مياه', 'مخازن', 'ساحة', 'سكن داخلي'];

    protected $fillable = [
        'branch_id',
        'facility_type',
        'count',
        'condition_status',
        'notes',
    ];
}
