<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أعمدة الطالب الجديدة (002): الإعفاء من الحاسوب (يُشتق ولا يُدخل يدوياً) وكون الدراسة السابقة بالخارج.
 * أعمدة إضافية بقيم افتراضية false فلا يتغير أي صف قائم. فهرس academic_status فقط إن لم يوجد.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('students')) {
            return;
        }

        Schema::table('students', function (Blueprint $table) {
            if (! Schema::hasColumn('students', 'computer_exempt')) {
                $table->boolean('computer_exempt')->default(false);
            }
            if (! Schema::hasColumn('students', 'computer_exempt_at')) {
                $table->timestamp('computer_exempt_at')->nullable();
            }
            if (! Schema::hasColumn('students', 'studied_abroad')) {
                $table->boolean('studied_abroad')->default(false);
            }
        });

        if (Schema::hasColumn('students', 'academic_status') && ! Schema::hasIndex('students', ['academic_status'])) {
            Schema::table('students', function (Blueprint $table) {
                $table->index('academic_status', 'idx_students_academic_status');
            });
        }
    }

    public function down(): void
    {
        // Additive release: never dropped by a rollback.
    }
};
