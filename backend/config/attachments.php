<?php

// Limits of the files attached to tasks, projects and comments (P3-08).
return [
    // The largest file an upload accepts, in bytes (10 MB). PHP must take it too: upload_max_filesize and post_max_size.
    'max_bytes' => (int) env('ATTACHMENT_MAX_BYTES', 10 * 1024 * 1024),

    // Uploads one person may send in a minute, counted before anything else is looked at.
    'uploads_per_minute' => (int) env('ATTACHMENT_UPLOADS_PER_MINUTE', 30),
];
