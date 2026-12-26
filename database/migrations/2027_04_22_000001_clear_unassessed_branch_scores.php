<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The score columns were added with the defaults 85 and «A», so branches that nobody visited show an assessment.
 * 0 means «not assessed». Branches with a real assessment are left as they are. No table is rebuilt.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('branches')->whereNotExists(fn ($q) => $q->from('branch_assessments')->whereColumn('branch_assessments.branch_id', 'branches.id'))
            ->update(['latest_score' => 0, 'latest_rating' => '']);
    }

    public function down(): void
    {
        // The figures taken away were never measured.
    }
};
