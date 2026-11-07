<?php

namespace App\Models\Marks;

use Illuminate\Database\Eloquent\Model;

/** Which grade system governs an academic year: LEGACY (read-only old screens) or MARKS (feature 004). */
class AcademicYearGradeSystem extends Model
{
    public const LEGACY = 'LEGACY';
    public const MARKS = 'MARKS';
    public const SYSTEMS = [self::LEGACY, self::MARKS];

    protected $table = 'academic_year_grade_systems';

    protected $guarded = ['id'];

    protected $casts = ['decided_at' => 'datetime'];
}
