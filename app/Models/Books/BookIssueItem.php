<?php

namespace App\Models\Books;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BookIssueItem extends Model
{
    public $timestamps = false;

    protected $table = 'textbook_issue_items';

    protected $guarded = ['id'];

    protected $casts = ['textbook_id' => 'integer', 'quantity' => 'integer', 'received_quantity' => 'integer'];

    public function book(): BelongsTo
    {
        return $this->belongsTo(Textbook::class, 'textbook_id');
    }
}
