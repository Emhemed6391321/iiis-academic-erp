<?php

use App\Services\Academic\ReviewItemRecorder;
use App\Services\Academic\YearLifecycleMapper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 003 / data-model 1.1 / research R6: unified year lifecycle and editable labels.
 *  - additive columns only; legacy is_current / is_locked / status are NEVER rewritten here;
 *  - lifecycle is derived from the legacy flags (YearLifecycleMapper); anomalies become review items, never guesses;
 *  - Hijri labels are proposals (label_hijri_is_proposed = true) computed from the Gregorian label.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academic_years')) {
            return;
        }

        $added = false;

        if (! Schema::hasColumn('academic_years', 'lifecycle')) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->string('lifecycle', 10)->default(YearLifecycleMapper::DRAFT);
                $table->index('lifecycle', 'idx_academic_years_lifecycle');
            });
            $added = true;
        }

        if (! Schema::hasColumn('academic_years', 'label_gregorian')) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->string('label_gregorian', 9)->nullable();
                $table->unique('label_gregorian', 'uq_academic_years_label_gregorian');
            });
            $added = true;
        }

        if (! Schema::hasColumn('academic_years', 'label_hijri')) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->string('label_hijri', 9)->nullable();
            });
            $added = true;
        }

        if (! Schema::hasColumn('academic_years', 'label_hijri_is_proposed')) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->boolean('label_hijri_is_proposed')->default(false);
            });
            $added = true;
        }

        if (! Schema::hasColumn('academic_years', 'is_historical')) {
            Schema::table('academic_years', function (Blueprint $table): void {
                $table->boolean('is_historical')->default(false);
                $table->index('is_historical', 'idx_academic_years_is_historical');
            });
            $added = true;
        }

        if ($added) {
            $this->backfill();
        }
    }

    public function down(): void
    {
        // Additive migration: rollbacks never drop academic data. Restore from the 001 backup instead.
    }

    /** Computes lifecycle and labels from the legacy flags. Public so the rehearsal tests can run it on fixtures. */
    public function backfill(): void
    {
        $recorder = app(ReviewItemRecorder::class);
        $rows = DB::table('academic_years')->orderBy('id')->get();
        $lifecycle = [];
        $labels = [];
        $usedLabels = [];

        foreach ($rows as $row) {
            $map = YearLifecycleMapper::fromLegacy((bool) $row->is_current, (bool) $row->is_locked, $row->status);
            $lifecycle[$row->id] = $map['lifecycle'];
            foreach ($map['issues'] as $issue) {
                $recorder->record($issue, 'academic_year', $row->id, ['status' => $row->status, 'is_current' => (bool) $row->is_current]);
            }

            $label = YearLifecycleMapper::labelFromCodeOrName($row->code, $row->name);
            if ($label === null) {
                $recorder->record('YEAR_LABEL_INVALID', 'academic_year', $row->id, ['code' => $row->code, 'name' => $row->name]);
                $labels[$row->id] = null;

                continue;
            }
            if (isset($usedLabels[$label])) {
                $recorder->record('YEAR_LABEL_INVALID', 'academic_year', $row->id, ['code' => $row->code, 'name' => $row->name, 'duplicate_of_id' => $usedLabels[$label]]);
                $labels[$row->id] = null;

                continue;
            }
            $usedLabels[$label] = $row->id;
            $labels[$row->id] = $label;
        }

        // one active year at most: the latest activation stays ACTIVE, the others are closed with a review item
        $activeIds = array_keys(array_filter($lifecycle, fn ($l) => $l === YearLifecycleMapper::ACTIVE));
        if (count($activeIds) > 1) {
            $activated = DB::table('academic_years')->whereIn('id', $activeIds)
                ->orderByRaw('activated_at IS NULL')->orderByDesc('activated_at')->orderByDesc('id')->pluck('id')->all();
            $keep = array_shift($activated);
            foreach ($activated as $id) {
                $lifecycle[$id] = YearLifecycleMapper::CLOSED;
                $recorder->record('AMBIGUOUS_YEAR_STATE', 'academic_year', $id, ['reason' => 'two current years; kept ' . $keep . ' active']);
            }
        }

        foreach ($rows as $row) {
            $update = ['lifecycle' => $lifecycle[$row->id]];
            if ($labels[$row->id] !== null && ($row->label_gregorian === null || $row->label_gregorian === '')) {
                $update['label_gregorian'] = $labels[$row->id];
                if (($row->label_hijri ?? '') === '') {
                    $update['label_hijri'] = YearLifecycleMapper::hijriProposal($labels[$row->id]);
                    $update['label_hijri_is_proposed'] = true;
                }
            }
            DB::table('academic_years')->where('id', $row->id)->update($update);
        }
    }
};
