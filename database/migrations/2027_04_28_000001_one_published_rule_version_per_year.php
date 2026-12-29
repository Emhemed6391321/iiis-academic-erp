<?php

use App\Services\Audit\AuditLedger;
use App\Services\Audit\AuditRecord;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2.45.0: a year has one PUBLISHED rule-set version at most. Until now an older version stayed PUBLISHED after a newer one
 * replaced it. Those go back to DRAFT; the version in force does not change. Their snapshot stays, because sheets opened on
 * them still read it until the next publish moves those sheets. No mark, sheet or result is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $sets = DB::table('rule_set_versions')->whereIn('status', ['PUBLISHED', 'FROZEN'])->groupBy('rule_set_id')
            ->selectRaw('rule_set_id, max(version_no) as in_force')->pluck('in_force', 'rule_set_id');
        foreach ($sets as $setId => $inForce) {
            foreach (DB::table('rule_set_versions')->where('rule_set_id', $setId)->where('status', 'PUBLISHED')->where('version_no', '<', $inForce)->get(['id', 'version_no', 'row_version']) as $old) {
                DB::transaction(function () use ($old, $inForce): void {
                    DB::table('rule_set_versions')->where('id', $old->id)->update([
                        'status' => 'DRAFT', 'published_at' => null, 'published_by' => null, 'row_version' => $old->row_version + 1, 'updated_at' => now(),
                    ]);
                    app(AuditLedger::class)->record(new AuditRecord(
                        eventType: 'RULE_VERSION_WITHDRAWN', entityType: 'rule_set_version', entityId: $old->id,
                        old: ['status' => 'PUBLISHED'], new: ['status' => 'DRAFT'], reason: "حلّ محله الإصدار {$inForce}",
                    ), allowSystemActor: true);
                });
            }
        }
    }

    public function down(): void
    {
        // A withdrawn version is published again from the screen, after validation.
    }
};
