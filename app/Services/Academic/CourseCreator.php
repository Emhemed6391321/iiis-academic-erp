<?php

namespace App\Services\Academic;

use App\Models\Course;

/**
 * Creates a course of one academic year with the standard grading defaults. Shared by CourseController::store and the
 * rules form import so both produce the same course. Linking to the subject catalogue stays with the caller.
 */
final class CourseCreator
{
    /**
     * @param  array<string, mixed>  $in  name, code, department_id, study_year_id, weekly_hours (required); the rest optional
     */
    public function create(?int $yearId, array $in, ?int $subjectId = null): Course
    {
        $studyYearId = (int) $in['study_year_id'];
        $weeklyHours = (int) $in['weekly_hours'];

        $filled = static fn (string $key): bool => array_key_exists($key, $in) && $in[$key] !== null && $in[$key] !== '';

        // Auto-assign assessment system matching Grading Control page
        $assessmentSystem = $filled('assessment_system') ? $in['assessment_system'] : null;
        if (! $assessmentSystem) {
            $assessmentSystem = ($studyYearId === 3) ? 'ANNUAL_PERIODS_SYSTEM' : 'SEMESTER_SYSTEM';
        }

        // Standard grading defaults aligned with Grading Sheet
        $maxScore = $filled('max_score') ? floatval($in['max_score']) : ($weeklyHours === 1 ? 40 : 80);
        $passMinScore = $filled('pass_min_score') ? floatval($in['pass_min_score']) : ($maxScore * 0.5);
        $secondRoundMax = $filled('second_round_max') ? floatval($in['second_round_max']) : ($maxScore * 0.5);

        // Mandatory 40% rule threshold
        if ($filled('min_final_exam_score')) {
            $minFinalExamScore = floatval($in['min_final_exam_score']);
        } else {
            if ($assessmentSystem === 'ANNUAL_PERIODS_SYSTEM') {
                $minFinalExamScore = ($weeklyHours === 1) ? 9.6 : 19.2;
            } else {
                $minFinalExamScore = ($weeklyHours === 1) ? 11.2 : 22.4;
            }
        }

        $maxCoursework = $filled('max_coursework_grade') ? floatval($in['max_coursework_grade']) : ($maxScore * 0.5);
        $maxMidterm = $filled('max_midterm_grade') ? floatval($in['max_midterm_grade']) : ($weeklyHours === 1 ? 6 : 12);
        $maxFinal = $filled('max_final_grade') ? floatval($in['max_final_grade']) : ($maxScore * 0.5);

        $course = new Course();
        $course->academic_year_id = $yearId;
        $course->name = $in['name'];
        $course->code = strtoupper(trim((string) $in['code']));
        $course->department_id = (int) $in['department_id'];
        $course->study_year_id = $studyYearId;
        $course->semester = (int) ($filled('semester') ? $in['semester'] : 1);
        $course->weekly_hours = $weeklyHours;
        $course->credit_hours = $weeklyHours;
        $course->assessment_system = $assessmentSystem;
        $course->max_score = $maxScore;
        $course->pass_min_score = $passMinScore;
        $course->pass_grade = $passMinScore;
        $course->second_round_max = $secondRoundMax;
        $course->min_final_exam_score = $minFinalExamScore;
        $course->max_coursework_grade = $maxCoursework;
        $course->max_midterm_grade = $maxMidterm;
        $course->max_final_grade = $maxFinal;
        $course->course_type = $filled('course_type') ? $in['course_type'] : 'SPECIALIZED';
        $course->difficulty_level = (int) ($filled('difficulty_level') ? $in['difficulty_level'] : 5);
        $course->is_active = array_key_exists('is_active', $in) ? (bool) $in['is_active'] : true;
        if ($subjectId !== null) {
            $course->subject_id = $subjectId;
        }
        $course->save();

        return $course;
    }
}
