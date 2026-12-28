<?php

// Realtime channels (P3-09). The server itself: config/reverb.php; how the backend reaches it: config/broadcasting.php.
return [
    // How often one person may ask for channels in a minute. A page asks once when it opens, and again when the channels move.
    'subscriptions_per_minute' => (int) env('REALTIME_SUBSCRIPTIONS_PER_MINUTE', 120),
];
