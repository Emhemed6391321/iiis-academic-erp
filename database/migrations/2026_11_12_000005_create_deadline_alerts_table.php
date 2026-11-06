<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سجل تنبيهات اقتراب نهاية النوافذ (002). جدول تشغيلي جديد؛ لا مفتاح أجنبي على window_id
 * لأن النوافذ تُحذف مع حذف العام الدراسي الآمن والتنبيهات ليست سجلاً أكاديمياً.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deadline_alerts')) {
            return;
        }

        Schema::create('deadline_alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('window_id');
            $table->unsignedBigInteger('branch_id');
            $table->smallInteger('threshold_days');
            $table->dateTime('effective_end_at');
            $table->string('status', 10)->default('SENT');
            $table->unsignedBigInteger('notice_id')->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['window_id', 'branch_id', 'threshold_days', 'effective_end_at'], 'uq_deadline_alert');
            $table->index(['branch_id', 'sent_at'], 'idx_deadline_alert_branch_sent');
        });
    }

    public function down(): void
    {
        // Additive release: never dropped by a rollback.
    }
};
