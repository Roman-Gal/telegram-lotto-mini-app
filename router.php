<?php

// Development server only: php -S 127.0.0.1:8094 -t public router.php
$public = realpath(__DIR__.'/public');
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
$file = realpath($public.$path);
if ($file && str_starts_with($file, $public.DIRECTORY_SEPARATOR) && is_file($file)
    && !str_contains($path, '/.') && pathinfo($file, PATHINFO_EXTENSION) !== 'php') {
    return false;
}
require __DIR__.'/public/index.php';
