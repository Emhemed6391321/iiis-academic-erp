<?php

namespace App\Models\Videos;

use Illuminate\Database\Eloquent\Model;

/** What one user has watched of one video: times played, and the hundredths of the video that really played. */
class VideoView extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['plays' => 'integer', 'percent' => 'integer'];
}
