<?php

// Run once from the terminal:  C:\xampp\php\php.exe database\generate_key.php
// Adds a secret APP_KEY to .env. It encrypts the API tokens stored in the database.

if (PHP_SAPI !== 'cli') {
    exit('Run this from the terminal only.');
}

$path = __DIR__ . '/../.env';
$text = is_file($path) ? file_get_contents($path) : '';

if (preg_match('/^APP_KEY=.+$/m', $text)) {
    exit("APP_KEY already exists in .env. Not changed.\n");
}

$line = 'APP_KEY=base64:' . base64_encode(random_bytes(32));
file_put_contents($path, rtrim($text) . "\n" . $line . "\n");

echo "APP_KEY added to .env. Back it up: without it the saved API tokens cannot be read.\n";
