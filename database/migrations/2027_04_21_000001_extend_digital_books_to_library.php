<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contract item 5: the digital books become the library: a classification tree of three levels, curricula, decisions and regulations
 * beside the books, and a record of every opening and download. Idempotent; it deletes nothing.
 */
return new class extends Migration
{
    // a start the library staff rename and extend; the third level is theirs
    private const TREE = ['الكتب والمناهج' => ['الكتب المقررة', 'المذكرات', 'مفردات المناهج'], 'القرارات واللوائح' => ['القرارات', 'اللوائح', 'التعاميم']];

    public function up(): void
    {
        if (! Schema::hasTable('library_categories')) {
            Schema::create('library_categories', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('parent_id')->nullable()->constrained('library_categories')->restrictOnDelete();
                $table->string('name', 100);
                $table->unsignedTinyInteger('level'); // 1..3
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
            foreach (self::TREE as $name => $children) {
                $row = fn (string $name, int $level, ?int $parent) => ['name' => $name, 'level' => $level, 'parent_id' => $parent, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()];
                $parent = DB::table('library_categories')->insertGetId($row($name, 1, null));
                foreach ($children as $child) {
                    DB::table('library_categories')->insert($row($child, 2, $parent));
                }
            }
        }
        if (! Schema::hasColumn('digital_books', 'category_id')) {
            Schema::table('digital_books', function (Blueprint $table): void {
                $table->foreignId('subject_id')->nullable()->change(); // a decision has no subject
                $table->foreignId('category_id')->nullable()->constrained('library_categories')->restrictOnDelete();
                $table->foreignId('study_year_id')->nullable()->constrained('study_years')->restrictOnDelete(); // the subject's, when there is one
                $table->string('reference_no', 60)->nullable();
                $table->date('issued_on')->nullable();
                $table->text('description')->nullable();
                $table->text('search_text')->nullable(); // DigitalBook::fold() of the searched fields
                $table->boolean('hq_only')->default(false);
                $table->unsignedInteger('downloads')->default(0);
                $table->index(['category_id', 'status']);
            });
            foreach (DB::table('digital_books')->join('subjects', 'subjects.id', '=', 'digital_books.subject_id')->get(['digital_books.id', 'title', 'author', 'subjects.study_year_id']) as $book) {
                DB::table('digital_books')->where('id', $book->id)->update(['study_year_id' => $book->study_year_id, 'search_text' => \App\Models\DigitalBook::fold("{$book->title} {$book->author}")]);
            }
        }
        foreach (['view' => 'قراءة وثائق المكتبة الرقمية المعتمدة', 'manage' => 'رفع وثائق المكتبة الرقمية وتصنيفها', 'approve' => 'اعتماد وثائق المكتبة الرقمية وإيقافها'] as $permission => $label) {
            DB::table('permissions')->where('code', "digital_books.{$permission}")->update(['display_name' => $label]);
        }
        if (! Schema::hasTable('digital_book_accesses')) {
            Schema::create('digital_book_accesses', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('digital_book_id')->constrained('digital_books')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->string('action', 10); // open | download | review (read by its staff before the approval)
                $table->timestamp('created_at')->index();
                $table->index(['digital_book_id', 'action']);
            });
        }
    }

    public function down(): void
    {
        // The library holds documents and their history; a rollback removes nothing.
    }
};
