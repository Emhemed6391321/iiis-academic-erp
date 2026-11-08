<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feature 006 US1: the two pass-form types print from their own views instead of the generic stub. Additive and guarded: only a row
 * that still points at `documents.generic` is changed, so a view chosen on the server is never overwritten. No document is issued or
 * touched by this (issued documents keep their archived file and snapshot).
 */
return new class extends Migration
{
    private const VIEWS = [
        'TRANSFER_PASS_FORM' => 'documents.transfer_pass_form',
        'DIPLOMA_PASS_FORM' => 'documents.diploma_pass_form',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('document_types')) {
            return;
        }
        foreach (self::VIEWS as $code => $view) {
            DB::table('document_types')->where('code', $code)->where('template_view', 'documents.generic')->update(['template_view' => $view]);
        }
    }

    public function down(): void
    {
        // Reference data is never rolled back once documents may point at it.
    }
};
