<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The photo printed on the identity card of a teacher or an employee: a path in the encrypted vault. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['teachers', 'users'] as $table) {
            if (! Schema::hasColumn($table, 'photo_path')) {
                Schema::table($table, fn (Blueprint $t) => $t->string('photo_path', 255)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['teachers', 'users'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('photo_path'));
        }
    }
};
