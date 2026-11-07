<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 1.2 / research R8: section code on departments (the section = departments row).
 * Additive; the value 1 is set only on the official section (code DAWAH_USUL_ALDIN), never on any other row.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('departments') || Schema::hasColumn('departments', 'section_code')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table): void {
            $table->unsignedTinyInteger('section_code')->nullable();
            $table->unique('section_code', 'uq_departments_section_code');
        });

        DB::table('departments')->where('code', 'DAWAH_USUL_ALDIN')->whereNull('section_code')->update(['section_code' => 1]);
    }

    public function down(): void
    {
        // Additive: rollbacks keep the column and its values.
    }
};
