<?php

use App\Models\OperationalWindow;
use App\Services\Academic\ReviewItemRecorder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 1.4 / research R7: the ten assessment periods are rows of operational_windows.
 *  - additive columns only (period_key, level_scope, sort_order) and a unique (academic_year_id, period_key);
 *  - window_type is NEVER read for writing or modified: legacy rows keep their type and only receive the new keys;
 *  - a legacy row maps to a period key through OperationalWindow::LEGACY_PERIOD_ALIASES; when two rows of one year map
 *    to the same key the second stays keyless and a WINDOW_KEY_CONFLICT review item is recorded;
 *  - rerunning changes nothing; rollbacks never drop data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operational_windows')) {
            return;
        }

        if (! Schema::hasColumn('operational_windows', 'period_key')) {
            Schema::table('operational_windows', function (Blueprint $table): void {
                $table->string('period_key', 30)->nullable();
            });
        }
        if (! Schema::hasColumn('operational_windows', 'level_scope')) {
            Schema::table('operational_windows', function (Blueprint $table): void {
                $table->string('level_scope', 3)->default('ALL');
            });
        }
        if (! Schema::hasColumn('operational_windows', 'sort_order')) {
            Schema::table('operational_windows', function (Blueprint $table): void {
                $table->unsignedTinyInteger('sort_order')->nullable();
            });
        }

        $hasUnique = collect(Schema::getIndexes('operational_windows'))
            ->contains(fn (array $index) => $index['unique'] && $index['columns'] === ['academic_year_id', 'period_key']);
        if (! $hasUnique) {
            Schema::table('operational_windows', function (Blueprint $table): void {
                $table->unique(['academic_year_id', 'period_key'], 'uq_operational_windows_year_period');
            });
        }

        $this->mapLegacyKeys();
    }

    public function down(): void
    {
        // Additive migration: rollbacks never drop columns or windows. Restore from the 001 backup instead.
    }

    /** Public so the coexistence tests can run it on fixtures. Writes only the new columns. */
    public function mapLegacyKeys(): void
    {
        $recorder = app(ReviewItemRecorder::class);
        $order = array_flip(OperationalWindow::PERIOD_KEYS);

        $taken = [];
        foreach (DB::table('operational_windows')->whereNotNull('period_key')->get(['academic_year_id', 'period_key']) as $row) {
            $taken[$row->academic_year_id][$row->period_key] = true;
        }

        $rows = DB::table('operational_windows')->whereNull('period_key')->orderBy('academic_year_id')->orderBy('id')->get(['id', 'academic_year_id', 'window_type']);
        foreach ($rows as $row) {
            $key = OperationalWindow::periodKeyForLegacyType((string) $row->window_type);
            if ($key === null) {
                continue; // APPEALS, TRANSFERS ...: stay without a period key
            }
            if (isset($taken[$row->academic_year_id][$key])) {
                $recorder->record('WINDOW_KEY_CONFLICT', 'operational_window', $row->id, [
                    'window_type' => $row->window_type, 'period_key' => $key, 'academic_year_id' => $row->academic_year_id,
                ]);

                continue;
            }
            DB::table('operational_windows')->where('id', $row->id)->update(['period_key' => $key, 'sort_order' => $order[$key] + 1]);
            $taken[$row->academic_year_id][$key] = true;
        }
    }
};
