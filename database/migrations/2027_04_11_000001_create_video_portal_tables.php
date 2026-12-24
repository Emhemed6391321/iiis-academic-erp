<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Feature 013 (video portal): the videos, their likes and comments, and how much of each video every user has watched. New tables only. */
return new class extends Migration
{
    private const TABLES = ['video_views', 'video_comments', 'video_likes', 'videos'];

    public function up(): void
    {
        if (Schema::hasTable('videos')) {
            return;
        }
        Schema::create('videos', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->restrictOnDelete(); // null = staff training; the study year is the subject's
            $table->boolean('is_active')->default(true);
            $table->string('file_path', 120)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->unsignedInteger('duration')->default(0); // seconds
            $table->string('poster_path', 120)->nullable();
            $table->string('upload_key', 300)->nullable();   // name, size and date of the chosen file: the same file continues a cut upload
            $table->timestamp('ready_at')->nullable();       // null = the file is not complete yet
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('video_likes', function (Blueprint $table): void {
            $table->foreignId('video_id')->constrained('videos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['video_id', 'user_id']);
        });

        Schema::create('video_comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('video_id')->constrained('videos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('body', 1000);
            $table->foreignId('hidden_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('hidden_at')->nullable();
            $table->timestamps();
        });

        Schema::create('video_views', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('video_id')->constrained('videos')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('plays')->default(0);
            $table->char('watched', 100)->default(str_repeat('0', 100)); // one mark per hundredth of the video, 1 = really played
            $table->unsignedTinyInteger('percent')->default(0);
            $table->timestamps();

            $table->unique(['video_id', 'user_id'], 'uk_video_viewer');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("الجدول {$table} فيه بيانات، ولا يُحذف بالتراجع.");
            }
        }
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }
};
