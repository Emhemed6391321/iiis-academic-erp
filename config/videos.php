<?php

/*
 | Feature 013 (video portal). The files live in storage/app/videos (disk "videos"), outside every folder the backup copies: the
 | uploader keeps the original. The limits fit the live server (17 GB free, 16 PHP threads at most, 12 MB per uploaded file).
 */
return [
    'max_file_mb' => 200,
    'quota_gb' => 8,          // all videos together, disabled ones included
    'keep_free_gb' => 5,      // an upload never takes the disk below this
    'part_kb' => 2048,        // one upload request
    'piece_kb' => 1024,       // one answer to the player: small, so a viewer on a slow line does not hold a PHP thread
    'unfinished_days' => 3,   // an upload untouched for this long gives its space back
];
