<?php

namespace App\Models\Books;

use App\Models\Student;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One copy a student received in an academic year. A wrong tick is cancelled with a reason, never deleted. */
class BookHandout extends Model
{
    protected $table = 'textbook_handouts';

    protected $guarded = ['id'];

    protected $casts = ['textbook_id' => 'integer', 'student_id' => 'integer', 'branch_id' => 'integer', 'cancelled_at' => 'datetime'];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Textbook::class, 'textbook_id');
    }
}
