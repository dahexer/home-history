<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/Database.php';
$db = new HomeHistory\Database(dirname(__DIR__) . '/storage/home-history.sqlite');
$db->migrate();
if ($argc < 4) { fwrite(STDERR, "Usage: php bin/create-admin.php 'Name' email@example.com 'strong password'\n"); exit(1); }
if (!filter_var($argv[2], FILTER_VALIDATE_EMAIL) || strlen($argv[3]) < 12) { fwrite(STDERR, "Use a valid email and a password of at least 12 characters.\n"); exit(1); }
$stmt=$db->pdo()->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'admin')");
$stmt->execute([$argv[1],strtolower($argv[2]),password_hash($argv[3],PASSWORD_DEFAULT)]);
fwrite(STDOUT,"Administrator created.\n");
