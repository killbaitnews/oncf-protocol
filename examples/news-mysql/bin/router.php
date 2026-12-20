<?php
declare(strict_types=1);

// Router for the local PHP development server; production uses the web server.
if (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) === '/style.css') {
    return false;
}
require dirname(__DIR__) . '/public/index.php';
