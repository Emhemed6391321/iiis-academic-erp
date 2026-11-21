<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The transfer pass form can be issued for the first semester alone (term S1); null means the whole year, as before. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('issued_documents') && ! Schema::hasColumn('issued_documents', 'term')) {
            Schema::table('issued_documents', function (Blueprint $table): void {
                $table->string('term', 8)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Issued documents are never altered by a rollback.
    }
};
