<?php
declare(strict_types=1);

use HomeHistory\Database;
use PHPUnit\Framework\TestCase;

final class DatabaseTest extends TestCase
{
    private string $path;
    private Database $database;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'home-history-test-');
        $this->database = new Database($this->path);
        $this->database->migrate();
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @unlink($this->path . '-wal');
        @unlink($this->path . '-shm');
    }

    public function testMigrationCreatesCoreTablesAndProperty(): void
    {
        $tables = $this->database->pdo()->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        self::assertContains('users', $tables);
        self::assertContains('entries', $tables);
        self::assertContains('followups', $tables);
        self::assertContains('documents', $tables);
        self::assertContains('audit_log', $tables);
        self::assertSame('My Home', $this->database->pdo()->query('SELECT name FROM properties WHERE id=1')->fetchColumn());
    }

    public function testViewerAndAdministratorRolesAreConstrained(): void
    {
        $statement = $this->database->pdo()->prepare('INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,?)');
        $statement->execute(['Viewer','viewer@example.test','hash','viewer']);
        $this->expectException(PDOException::class);
        $statement->execute(['Invalid','invalid@example.test','hash','owner']);
    }

    public function testDeletingEntryCascadesFollowups(): void
    {
        $pdo=$this->database->pdo();
        $pdo->exec("INSERT INTO users(name,email,password_hash,role) VALUES('Admin','a@example.test','hash','admin')");
        $pdo->exec("INSERT INTO entries(reference,title,body,category,area,priority,status,visibility,event_at,created_by) VALUES('HH-TEST','Leak','Pipe leak','issue','kitchen','high','open','public','2026-01-01 10:00:00',1)");
        $pdo->exec("INSERT INTO followups(entry_id,body,event_at,created_by) VALUES(1,'Fixed','2026-01-02 10:00:00',1)");
        $pdo->exec('DELETE FROM entries WHERE id=1');
        self::assertSame(0,(int)$pdo->query('SELECT COUNT(*) FROM followups')->fetchColumn());
    }
}

