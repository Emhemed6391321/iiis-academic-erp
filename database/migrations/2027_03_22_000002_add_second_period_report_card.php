<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner request 2026-12-20: year 3 gets a second-period report card with the design, conditions and signature slot of the first-period
 * card. The type and its template start as copies of the first-period ones as they are now, so a layout the administration changed is
 * kept. Insert-only and idempotent; a rollback removes nothing (issued documents point at it).
 */
return new class extends Migration
{
    private const CODE = 'P2_REPORT_CARD';

    private const NAME = 'بطاقة الفترة الثانية';

    public function up(): void
    {
        if (! Schema::hasTable('document_types') || ! Schema::hasTable('document_templates')) {
            return;
        }
        $source = DB::table('document_types')->where('code', 'P1_REPORT_CARD')->first();
        if ($source === null || DB::table('document_types')->where('code', self::CODE)->exists()) {
            return;
        }
        $now = now();
        DB::transaction(function () use ($source, $now): void {
            $type = (array) $source;
            unset($type['id']);
            $typeId = DB::table('document_types')->insertGetId([
                'code' => self::CODE, 'serial_prefix' => 'PSC', 'name_ar' => self::NAME, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ] + $type);

            foreach (DB::table('document_templates')->where('document_type_id', $source->id)->where('status', 'PUBLISHED')->orderBy('id')->get() as $template) {
                $config = json_decode((string) $template->config, true) ?: [];
                $config['title'] = self::NAME;
                DB::table('document_templates')->insert([
                    'document_type_id' => $typeId, 'academic_year_id' => $template->academic_year_id, 'version' => 1, 'status' => 'PUBLISHED',
                    'config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        // Reference data is never removed by a rollback (issued documents point at it).
    }
};
