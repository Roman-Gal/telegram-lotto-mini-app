<?php

namespace App\Lotto;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class RunStore
{
    private ?\PDO $database = null;

    public function __construct(private readonly string $databasePath) {}

    private function db(): \PDO
    {
        if ($this->database !== null) {
            return $this->database;
        }
        $directory = dirname($this->databasePath);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the application data directory.');
        }
        $db = new \PDO('sqlite:'.$this->databasePath, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS runs (id TEXT PRIMARY KEY, owner TEXT NOT NULL, created_at TEXT NOT NULL, state TEXT NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS runs_owner_created ON runs(owner, created_at DESC)');
        $db->exec('CREATE TABLE IF NOT EXISTS rate_limits (owner TEXT NOT NULL, bucket TEXT NOT NULL, window INTEGER NOT NULL, count INTEGER NOT NULL, PRIMARY KEY(owner, bucket))');
        return $this->database = $db;
    }

    public function consume(string $owner, string $bucket, int $limit, int $seconds): void
    {
        $allowed = $this->transaction(static function (\PDO $db) use ($owner, $bucket, $limit, $seconds): bool {
            $window = intdiv(time(), $seconds);
            $query = $db->prepare('INSERT INTO rate_limits(owner, bucket, window, count) VALUES (?, ?, ?, 1)
                ON CONFLICT(owner, bucket) DO UPDATE SET window = excluded.window,
                count = CASE WHEN rate_limits.window = excluded.window THEN rate_limits.count + 1 ELSE 1 END');
            $query->execute([$owner, $bucket, $window]);
            $query = $db->prepare('SELECT count FROM rate_limits WHERE owner = ? AND bucket = ?');
            $query->execute([$owner, $bucket]);
            return (int) $query->fetchColumn() <= $limit;
        });
        if (!$allowed) {
            throw new TooManyRequestsHttpException($seconds, 'Забагато запитів. Зачекай трохи та продовж симуляцію.');
        }
    }

    public function history(string $owner): array
    {
        $query = $this->db()->prepare('SELECT state FROM runs WHERE owner = ? ORDER BY created_at DESC, rowid DESC LIMIT 30');
        $query->execute([$owner]);
        return array_map(fn (string $state) => json_decode($state, true, 32, JSON_THROW_ON_ERROR), $query->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function create(string $owner, array $ticket): array
    {
        return $this->transaction(function (\PDO $db) use ($owner, $ticket): array {
            foreach ($this->history($owner) as $existing) {
                if ($existing['status'] === 'running') {
                    throw new ConflictHttpException('Спочатку зупини або продовж поточну симуляцію.');
                }
            }
            $run = [
                'id' => bin2hex(random_bytes(16)), 'ticket' => $ticket, 'attempts' => 0,
                'matches' => array_fill(0, 7, 0), 'bestMatch' => 0, 'lastDraw' => [],
                'afterWin' => [], 'status' => 'running', 'computeMs' => 0,
                'createdAt' => gmdate('c'), 'updatedAt' => gmdate('c'), 'version' => 0,
            ];
            $query = $db->prepare('INSERT INTO runs (id, owner, created_at, state) VALUES (?, ?, ?, ?)');
            $query->execute([$run['id'], $owner, $run['createdAt'], json_encode($run, JSON_THROW_ON_ERROR)]);
            return $run;
        });
    }

    // Version matching makes retrying a timed-out batch safe: a completed batch is not run twice.
    public function mutate(string $owner, string $id, int $version, callable $change): array
    {
        return $this->transaction(function (\PDO $db) use ($owner, $id, $version, $change): array {
            $query = $db->prepare('SELECT state FROM runs WHERE id = ? AND owner = ?');
            $query->execute([$id, $owner]);
            $state = $query->fetchColumn();
            if ($state === false) {
                throw new NotFoundHttpException('Симуляцію не знайдено.');
            }
            $run = json_decode($state, true, 32, JSON_THROW_ON_ERROR);
            if ($version !== $run['version']) {
                return $run;
            }
            $run = $change($run);
            $run['version']++;
            $run['updatedAt'] = gmdate('c');
            $update = $db->prepare('UPDATE runs SET state = ? WHERE id = ? AND owner = ?');
            $update->execute([json_encode($run, JSON_THROW_ON_ERROR), $id, $owner]);
            return $run;
        });
    }

    private function transaction(callable $work): mixed
    {
        $db = $this->db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work($db);
            $db->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
}
