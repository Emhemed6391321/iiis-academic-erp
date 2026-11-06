<?php

use App\Services\Safety\AppendOnlyGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * توسعة طلبات وقرارات الاعتماد (002). كل التغييرات إضافية:
 *  - أعمدة جديدة قابلة للإفراغ (لا إعادة بناء للجدول في SQLite) وفهارس مشروطة بـ hasIndex.
 *  - تعبئة request_no للطلبات القائمة (REQ-<سنة الإنشاء>-<المعرف>) دون تغيير أي قيمة أخرى.
 *  - تعبئة decision_type/branch_id للقرارات القائمة بحزم صغيرة قبل تركيب مانع التعديل (trg_decision_*).
 * آمن للتكرار.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('administrative_requests')) {
            Schema::table('administrative_requests', function (Blueprint $table) {
                if (! Schema::hasColumn('administrative_requests', 'request_no')) {
                    $table->string('request_no', 30)->nullable();
                }
                if (! Schema::hasColumn('administrative_requests', 'student_id')) {
                    $table->unsignedBigInteger('student_id')->nullable();
                }
                if (! Schema::hasColumn('administrative_requests', 'reasons')) {
                    $table->text('reasons')->nullable();
                }
                if (! Schema::hasColumn('administrative_requests', 'payload')) {
                    $table->text('payload')->nullable();
                }
                if (! Schema::hasColumn('administrative_requests', 'source_type')) {
                    $table->string('source_type', 40)->nullable();
                }
                if (! Schema::hasColumn('administrative_requests', 'source_id')) {
                    $table->unsignedBigInteger('source_id')->nullable();
                }
                if (! Schema::hasColumn('administrative_requests', 'workflow_managed')) {
                    $table->boolean('workflow_managed')->default(false);
                }
                if (! Schema::hasColumn('administrative_requests', 'notified_at')) {
                    $table->timestamp('notified_at')->nullable();
                }
            });

            // Backfill request_no BEFORE the unique index so the index can never fail on duplicates.
            DB::table('administrative_requests')->whereNull('request_no')->orderBy('id')->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $year = $row->created_at ? substr((string) $row->created_at, 0, 4) : date('Y');
                    DB::table('administrative_requests')->where('id', $row->id)->whereNull('request_no')
                        ->update(['request_no' => sprintf('REQ-%s-%06d', $year, $row->id)]);
                }
            });

            Schema::table('administrative_requests', function (Blueprint $table) {
                if (! Schema::hasIndex('administrative_requests', 'uq_adminreq_no')) {
                    $table->unique('request_no', 'uq_adminreq_no');
                }
                if (! Schema::hasIndex('administrative_requests', 'idx_adminreq_student')) {
                    $table->index('student_id', 'idx_adminreq_student');
                }
                if (! Schema::hasIndex('administrative_requests', 'uq_adminreq_source')) {
                    $table->unique(['source_type', 'source_id', 'request_type'], 'uq_adminreq_source');
                }
            });
        }

        if (! Schema::hasTable('administrative_request_files') && Schema::hasTable('administrative_requests')) {
            Schema::create('administrative_request_files', function (Blueprint $table) {
                $table->id();
                $table->foreignId('request_id')->constrained('administrative_requests')->restrictOnDelete();
                $table->string('slot', 40);
                $table->string('label', 150)->nullable();
                $table->string('original_name', 255);
                $table->string('vault_path', 255);
                $table->string('mime_type', 80);
                $table->unsignedBigInteger('file_size');
                $table->string('file_hash', 64);
                $table->unsignedBigInteger('uploaded_by')->nullable();
                $table->timestamps();

                $table->index('request_id', 'idx_admreq_files_request');
            });
        }

        if (Schema::hasTable('administrative_decisions')) {
            Schema::table('administrative_decisions', function (Blueprint $table) {
                if (! Schema::hasColumn('administrative_decisions', 'decision_type')) {
                    $table->string('decision_type', 40)->nullable();
                }
                if (! Schema::hasColumn('administrative_decisions', 'student_id')) {
                    $table->unsignedBigInteger('student_id')->nullable();
                }
                if (! Schema::hasColumn('administrative_decisions', 'branch_id')) {
                    $table->unsignedBigInteger('branch_id')->nullable();
                }
                if (! Schema::hasColumn('administrative_decisions', 'supersedes_decision_id')) {
                    $table->unsignedBigInteger('supersedes_decision_id')->nullable();
                }
                if (! Schema::hasColumn('administrative_decisions', 'reasons')) {
                    $table->text('reasons')->nullable();
                }
            });

            Schema::table('administrative_decisions', function (Blueprint $table) {
                foreach (['decision_type', 'student_id', 'branch_id', 'supersedes_decision_id'] as $col) {
                    if (! Schema::hasIndex('administrative_decisions', "idx_admdec_{$col}")) {
                        $table->index($col, "idx_admdec_{$col}");
                    }
                }
            });

            $guard = app(AppendOnlyGuard::class);
            $needsBackfill = DB::table('administrative_decisions')->whereNull('decision_type')->exists();
            if ($needsBackfill && $guard->isInstalled('administrative_decisions')) {
                // Re-run on a database that already has the triggers and legacy rows still to fill.
                $guard->remove(['administrative_decisions']);
            }
            try {
                DB::table('administrative_decisions')->whereNull('decision_type')->orderBy('id')->chunkById(200, function ($rows) {
                    foreach ($rows as $row) {
                        $req = DB::table('administrative_requests')->where('id', $row->request_id)->first(['request_type', 'branch_id', 'student_id']);
                        if (! $req) {
                            continue;
                        }
                        DB::table('administrative_decisions')->where('id', $row->id)->update([
                            'decision_type' => $req->request_type,
                            'branch_id' => $req->branch_id,
                            'student_id' => $req->student_id ?? null,
                        ]);
                    }
                });
            } finally {
                // Triggers last, and always restored (the only trigger DDL lives in AppendOnlyGuard).
                $guard->install(['administrative_decisions']);
            }
        }
    }

    public function down(): void
    {
        // Additive release: never dropped by a rollback.
    }
};
