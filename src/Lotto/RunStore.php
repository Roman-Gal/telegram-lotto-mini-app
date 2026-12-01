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
        $db->exec('CREATE TABLE IF NOT EXISTS background_jobs (run_id TEXT PRIMARY KEY, owner TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, served INTEGER NOT NULL DEFAULT 0)');
        $db->exec("CREATE TABLE IF NOT EXISTS notifications (run_id TEXT PRIMARY KEY, owner TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, available_at INTEGER NOT NULL DEFAULT 0, lease_token TEXT, lease_until INTEGER NOT NULL DEFAULT 0, error_code INTEGER)");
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
        $query = $this->db()->prepare('SELECT r.state, n.state AS notification_status FROM runs r LEFT JOIN notifications n ON n.run_id = r.id WHERE r.owner = ? ORDER BY r.created_at DESC, r.rowid DESC LIMIT 30');
        $query->execute([$owner]);
        return array_map($this->hydrate(...), $query->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function hydrate(array $row): array
    {
        $run = json_decode($row['state'], true, 32, JSON_THROW_ON_ERROR);
        $run['mode'] ??= 'foreground';
        $run['notify'] ??= false;
        $run['notificationStatus'] = $row['notification_status'] ?? null;
        return $run;
    }

    public function find(string $owner, string $id): array
    {
        $query = $this->db()->prepare('SELECT r.state, n.state AS notification_status FROM runs r LEFT JOIN notifications n ON n.run_id = r.id WHERE r.id = ? AND r.owner = ?');
        $query->execute([$id, $owner]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new NotFoundHttpException('Симуляцію не знайдено.');
        }
        return $this->hydrate($row);
    }

    public function create(string $owner, array $ticket, string $mode = 'foreground', bool $notify = false): array
    {
        if (!in_array($mode, ['foreground', 'background'], true) || ($notify && $mode !== 'background')) {
            throw new \InvalidArgumentException('Invalid simulation mode.');
        }
        return $this->transaction(function (\PDO $db) use ($owner, $ticket, $mode, $notify): array {
            foreach ($this->history($owner) as $existing) {
                if (in_array($existing['status'], ['running', 'paused'], true)) {
                    throw new ConflictHttpException('Спочатку зупини або продовж поточну симуляцію.');
                }
            }
            $run = [
                'id' => bin2hex(random_bytes(16)), 'ticket' => $ticket, 'attempts' => 0,
                'matches' => array_fill(0, 7, 0), 'bestMatch' => 0, 'lastDraw' => [],
                'afterWin' => [], 'status' => 'running', 'computeMs' => 0,
                'mode' => $mode, 'notify' => $notify,
                'createdAt' => gmdate('c'), 'updatedAt' => gmdate('c'), 'version' => 0,
            ];
            $query = $db->prepare('INSERT INTO runs (id, owner, created_at, state) VALUES (?, ?, ?, ?)');
            $query->execute([$run['id'], $owner, $run['createdAt'], json_encode($run, JSON_THROW_ON_ERROR)]);
            if ($mode === 'background') {
                $job = $db->prepare('INSERT INTO background_jobs(run_id, owner) VALUES (?, ?)');
                $job->execute([$run['id'], $owner]);
            }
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
            $job = $db->prepare('UPDATE background_jobs SET active = ? WHERE run_id = ? AND owner = ?');
            $job->execute([$run['status'] === 'running' ? 1 : 0, $id, $owner]);
            if ($run['status'] === 'won' && ($run['mode'] ?? '') === 'background' && ($run['notify'] ?? false)) {
                $notification = $db->prepare('INSERT OR IGNORE INTO notifications(run_id, owner) VALUES (?, ?)');
                $notification->execute([$id, $owner]);
            }
            return $run;
        });
    }

    public function nextBackgroundRun(): ?array
    {
        return $this->transaction(function (\PDO $db): ?array {
            $row = $db->query('SELECT j.run_id, j.owner, r.state FROM background_jobs j JOIN runs r ON r.id = j.run_id WHERE j.active = 1 ORDER BY j.served, j.rowid LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }
            $run = json_decode($row['state'], true, 32, JSON_THROW_ON_ERROR);
            $update = $db->prepare('UPDATE background_jobs SET served = (SELECT COALESCE(MAX(served), 0) + 1 FROM background_jobs), active = ? WHERE run_id = ?');
            $update->execute([$run['status'] === 'running' && ($run['mode'] ?? '') === 'background' ? 1 : 0, $row['run_id']]);
            return ['owner' => $row['owner'], 'run' => $run];
        });
    }

    public function claimNotification(int $now): ?array
    {
        return $this->transaction(function (\PDO $db) use ($now): ?array {
            $exhausted = $db->prepare("UPDATE notifications SET state = 'failed', lease_token = NULL, lease_until = 0 WHERE attempts >= 5 AND (state = 'pending' OR (state = 'sending' AND lease_until <= ?))");
            $exhausted->execute([$now]);
            $query = $db->prepare("SELECT * FROM notifications WHERE (state = 'pending' OR (state = 'sending' AND lease_until <= ?)) AND available_at <= ? AND attempts < 5 ORDER BY available_at, rowid LIMIT 1");
            $query->execute([$now, $now]);
            $job = $query->fetch(\PDO::FETCH_ASSOC);
            if ($job === false) {
                return null;
            }
            $job['lease_token'] = bin2hex(random_bytes(16));
            $job['attempts']++;
            $update = $db->prepare("UPDATE notifications SET state = 'sending', attempts = ?, lease_token = ?, lease_until = ? WHERE run_id = ?");
            $update->execute([$job['attempts'], $job['lease_token'], $now + 60, $job['run_id']]);
            return $job;
        });
    }

    public function finishNotification(array $job, ?int $errorCode = null, int $retryAfter = 0, ?int $now = null): void
    {
        $state = $errorCode === null ? 'sent' : (in_array($errorCode, [400, 401, 403, 404], true) || $job['attempts'] >= 5 ? 'failed' : 'pending');
        $available = ($now ?? time()) + max($retryAfter, min(3600, 60 * 2 ** ($job['attempts'] - 1)));
        $query = $this->db()->prepare("UPDATE notifications SET state = ?, available_at = ?, lease_until = 0, lease_token = NULL, error_code = ? WHERE run_id = ? AND lease_token = ? AND state = 'sending'");
        $query->execute([$state, $available, $errorCode, $job['run_id'], $job['lease_token']]);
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
