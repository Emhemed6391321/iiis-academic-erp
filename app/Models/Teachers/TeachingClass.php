<?php

namespace App\Models\Teachers;

use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\StudyYear;
use App\Models\Concerns\NeverDeleted;
use App\Models\Traits\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeachingClass extends Model
{
    use BelongsToBranch, NeverDeleted;

    protected $table = 'teaching_classes';

    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    public function studyYear(): BelongsTo { return $this->belongsTo(StudyYear::class); }
    public function department(): BelongsTo { return $this->belongsTo(Department::class); }
    public function academicYear(): BelongsTo { return $this->belongsTo(AcademicYear::class); }
}
