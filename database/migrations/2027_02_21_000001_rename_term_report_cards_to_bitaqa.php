<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * 2.18.3 (owner request 2027-02-28): the term report cards are called «بطاقة» instead of «صحيفة».
 * The type name changes in place. A published template is frozen, so its title changes by a new version: the current one is
 * retired and a copy with the new title is published. A name or title the administration already changed by hand is left as it is.
 * Documents already issued keep the title they were printed with. A rollback changes nothing.
 */
return new class extends Migration
{
    /** code => [old name, new name] */
    private const NAMES = [
        'S1_REPORT_CARD' => ['صحيفة الفصل الدراسي الأول', 'بطاقة الفصل الدراسي الأول'],
        'P1_REPORT_CARD' => ['صحيفة الفترة الأولى', 'بطاقة الفترة الأولى'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('document_types') || ! Schema::hasTable('document_templates')) {
            return;
        }
        $now = now();
        foreach (self::NAMES as $code => [$old, $new]) {
            $typeId = DB::table('document_types')->where('code', $code)->value('id');
            if ($typeId === null) {
                continue;
            }
            DB::table('document_types')->where('id', $typeId)->where('name_ar', $old)->update(['name_ar' => $new, 'updated_at' => $now]);

            $published = DB::table('document_templates')->where('document_type_id', $typeId)->where('status', 'PUBLISHED')->get();
            foreach ($published as $template) {
                $config = json_decode((string) $template->config, true) ?: [];
                if (($config['title'] ?? null) !== $old) {
                    continue;
                }
                $config['title'] = $new;
                $version = (int) DB::table('document_templates')->where('document_type_id', $typeId)->max('version') + 1;
                DB::transaction(function () use ($template, $config, $version, $typeId, $now): void {
                    DB::table('document_templates')->where('id', $template->id)->update(['status' => 'RETIRED', 'updated_at' => $now]);
                    DB::table('document_templates')->insert([
                        'document_type_id' => $typeId, 'academic_year_id' => $template->academic_year_id, 'version' => $version,
                        'status' => 'PUBLISHED', 'config' => json_encode($config, JSON_UNESCAPED_UNICODE),
                        'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                });
            }
        }
    }

    public function down(): void
    {
        // Names and template versions are never undone by a rollback.
    }
};
