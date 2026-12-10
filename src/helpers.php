<?php
declare(strict_types=1);

function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function selected(mixed $a, mixed $b): string { return (string)$a === (string)$b ? ' selected' : ''; }
function checked(bool $value): string { return $value ? ' checked' : ''; }
function csrf_field(\HomeHistory\App $app): string { return '<input type="hidden" name="_csrf" value="' . h($app->csrf()) . '">'; }
function badge(string $value): string { return '<span class="badge ' . h(str_replace('_','-',$value)) . '">' . h(ucwords(str_replace('_',' ',$value))) . '</span>'; }
function dt(string $value): string { try { return (new DateTimeImmutable($value))->format('j M Y, H:i'); } catch (Throwable) { return $value; } }
function valid_web_url(string $value): bool { $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME)); return in_array($scheme, ['http','https'], true) && filter_var($value, FILTER_VALIDATE_URL) !== false; }
