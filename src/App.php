<?php
declare(strict_types=1);

namespace HomeHistory;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class App
{
    public readonly PDO $db;
    public readonly string $root;
    public readonly array $config;

    public function __construct(string $root)
    {
        $this->root = $root;
        $this->loadEnv($root . '/.env');
        $this->config = [
            'name' => getenv('APP_NAME') ?: 'Home History',
            'url' => rtrim(getenv('APP_URL') ?: 'http://localhost:8080', '/'),
            'timezone' => getenv('APP_TIMEZONE') ?: 'Europe/London',
            'timeout' => (int)(getenv('SESSION_TIMEOUT') ?: 3600),
            'max_upload' => (int)(getenv('MAX_UPLOAD_MB') ?: 25) * 1024 * 1024,
            'debug' => filter_var(getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOL),
        ];
        $database = new Database($root . '/storage/home-history.sqlite');
        $database->migrate();
        $this->db = $database->pdo();
    }

    private function loadEnv(string $path): void
    {
        if (!is_file($path)) return;
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (getenv($key) === false) putenv($key . '=' . trim($value, "\"'"));
        }
    }

    public function user(): ?array
    {
        if (empty($_SESSION['user_id'])) return null;
        $stmt = $this->db->prepare('SELECT id,name,email,role,active FROM users WHERE id=? AND active=1');
        $stmt->execute([$_SESSION['user_id']]);
        return $stmt->fetch() ?: null;
    }

    public function requireLogin(): array
    {
        $user = $this->user();
        if (!$user) $this->redirect('/login');
        if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > $this->config['timeout']) {
            session_unset(); session_destroy(); $this->redirect('/login?expired=1');
        }
        $_SESSION['last_seen'] = time();
        return $user;
    }

    public function requireAdmin(): array
    {
        $user = $this->requireLogin();
        if ($user['role'] !== 'admin') $this->abort(403, 'Administrator access required.');
        return $user;
    }

    public function csrf(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public function verifyCsrf(): void
    {
        if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['_csrf'] ?? ''))) {
            $this->abort(419, 'This form expired. Please go back and try again.');
        }
    }

    public function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303); exit;
    }

    public function abort(int $code, string $message): never
    {
        http_response_code($code); $this->render('Error', '<section class="empty"><h1>' . h((string)$code) . '</h1><p>' . h($message) . '</p></section>'); exit;
    }

    public function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = compact('type', 'message');
    }

    public function audit(?int $userId, string $action, ?string $type = null, ?int $id = null, ?string $summary = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO audit_log(user_id,action,target_type,target_id,summary,ip) VALUES(?,?,?,?,?,?)');
        $stmt->execute([$userId, $action, $type, $id, $summary, $_SERVER['REMOTE_ADDR'] ?? null]);
    }

    public function property(): array
    {
        return $this->db->query('SELECT * FROM properties WHERE id=1')->fetch();
    }

    public function render(string $title, string $content, array $data = []): void
    {
        $user = $this->user(); $flashes = $_SESSION['flash'] ?? []; unset($_SESSION['flash']);
        $appName = h($this->config['name']); $pageTitle = h($title); $csrf = h($this->csrf());
        $nav = $user ? '<nav><a href="/">Dashboard</a><a href="/history">History</a><a href="/documents">Documents</a><a href="/exports">Exports</a>' . ($user['role'] === 'admin' ? '<a href="/settings">Settings</a><a href="/users">Users</a><a href="/audit">Audit</a>' : '') . '</nav>' : '';
        $flashHtml = implode('', array_map(fn($f) => '<div class="flash ' . h($f['type']) . '">' . h($f['message']) . '</div>', $flashes));
        $account = $user ? '<div class="account"><span>' . h($user['name']) . ' · ' . h(ucfirst($user['role'])) . '</span><form method="post" action="/logout"><input type="hidden" name="_csrf" value="' . $csrf . '"><button class="link">Log out</button></form></div>' : '';
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . $pageTitle . ' · ' . $appName . '</title><link rel="stylesheet" href="/assets/app.css"></head><body><header><a class="brand" href="/"><span class="brandmark">⌂</span><span>' . $appName . '</span></a>' . $nav . $account . '<button class="menu" aria-label="Toggle navigation">☰</button></header><main>' . $flashHtml . $content . '</main><footer>Home History · A private record of your property</footer><script src="/assets/app.js" defer></script></body></html>';
    }

    public function saveUpload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('The upload failed.');
        if (($file['size'] ?? 0) > $this->config['max_upload']) throw new RuntimeException('The file is too large.');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','application/pdf'=>'pdf','video/mp4'=>'mp4','video/webm'=>'webm','audio/mpeg'=>'mp3','audio/mp4'=>'m4a','audio/ogg'=>'ogg','audio/webm'=>'webm'];
        if (!isset($allowed[$mime])) throw new RuntimeException('This file type is not allowed.');
        $stored = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
        $target = $this->root . '/storage/uploads/' . $stored;
        if (!move_uploaded_file($file['tmp_name'], $target)) throw new RuntimeException('The upload could not be stored.');
        chmod($target, 0640);
        return ['original_name'=>basename((string)$file['name']), 'stored_name'=>$stored, 'mime_type'=>$mime, 'size'=>(int)$file['size'], 'checksum'=>hash_file('sha256',$target), 'kind'=>strtok($mime,'/')];
    }
}

