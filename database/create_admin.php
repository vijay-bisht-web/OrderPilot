<?php

if (PHP_SAPI !== 'cli') {
    exit('Run this from the terminal only.');
}

require __DIR__ . '/../config/database.php';

$name     = trim(readline('Name: '));
$email    = trim(readline('Email: '));
$password = readline('Password (min 8 characters): ');

if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
    exit("Invalid details. Nothing was saved.\n");
}

$hash = password_hash($password, PASSWORD_DEFAULT);

$statement = getConnection()->prepare(
    'INSERT INTO admins (name, email, password_hash) VALUES (?, ?, ?)'
);
$statement->execute([$name, $email, $hash]);

echo "Admin created.\n";