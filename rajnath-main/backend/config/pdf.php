<?php

return [
    // Headless Chromium used to print PDFs (Debian package "chromium"; see deploy/Dockerfile).
    // Any Chromium or chrome-headless-shell binary that supports --print-to-pdf works.
    'binary' => env('PDF_CHROME_BINARY', '/usr/bin/chromium'),
    'timeout' => (int) env('PDF_TIMEOUT', 45),
    // Chromium prints running at the same time on the server (web and queue together), and how long a
    // print waits for a free slot before it fails with "busy".
    'concurrency' => (int) env('PDF_CONCURRENCY', 2),
    'slot_wait' => (int) env('PDF_SLOT_WAIT', 30),
];
