<?php

declare(strict_types=1);

// Vercel entry point (vercel-php runtime). Rewritten from /api.php.
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/app.php';

handle_request();
