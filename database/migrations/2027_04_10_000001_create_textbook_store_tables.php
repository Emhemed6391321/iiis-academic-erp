<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 012 (textbook store): the paper textbooks, their movements, the issues from the central store to a branch, and who received a
 * copy. A balance is the sum of a store's movements (branch_id NULL = the central store); it is never stored. New tables only.
 */
return new class extends Migration
{
    private const TABLES = ['textbook_movements', 'textbook_handouts', 'textbook_issue_items', 'textbook_issues', 'textbooks'];

    public function up(): void
    {
        if (Schema::hasTable('textbooks')) {
            return;
        }
        Schema::create('textbooks', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 150);
            $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete(); // the study year is the subject's
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['subject_id', 'title'], 'uk_textbook_title');
        });

        Schema::create('textbook_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('status', 12)->default('PENDING'); // PENDING | RECEIVED | CANCELLED
            $table->string('notes', 300)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status'], 'idx_textbook_issue_branch');
        });

        Schema::create('textbook_issue_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('textbook_issue_id')->constrained('textbook_issues')->restrictOnDelete();
            $table->foreignId('textbook_id')->constrained('textbooks')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('received_quantity')->nullable();
            $table->string('difference_reason', 300)->nullable();

            $table->unique(['textbook_issue_id', 'textbook_id'], 'uk_textbook_issue_item');
        });

        Schema::create('textbook_handouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('textbook_id')->constrained('textbooks')->restrictOnDelete();
            $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
            $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete(); // the store the copy left
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->unsignedTinyInteger('active_slot')->nullable()->default(1); // NULL once cancelled, so the student can receive it again
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 300)->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'textbook_id', 'academic_year_id', 'active_slot'], 'uk_textbook_handout');
            $table->index(['academic_year_id', 'textbook_id'], 'idx_textbook_handout_year');
        });

        Schema::create('textbook_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('textbook_id')->constrained('textbooks')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete(); // NULL = the central store
            $table->string('type', 16); // App\Models\Books\BookMovement::TYPES
            $table->integer('quantity'); // signed: + into the store, - out of it
            $table->foreignId('textbook_issue_id')->nullable()->constrained('textbook_issues')->restrictOnDelete();
            $table->string('note', 300)->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');

            $table->index(['branch_id', 'textbook_id'], 'idx_textbook_movement_store');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("لا يمكن التراجع: الجدول {$table} يحتوي بيانات. تُستعاد النسخة الاحتياطية بدلاً من ذلك.");
            }
        }
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
