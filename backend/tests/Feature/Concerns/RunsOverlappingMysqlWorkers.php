<?php

namespace Tests\Feature\Concerns;

use PDO;

trait RunsOverlappingMysqlWorkers
{
    protected function runOverlappingWorkers(string $lockSql, array $lockParams, array $jobs, bool $waitForFirstWorker = false, ?\Closure $beforeUnlock = null): array
    {
        $cfg = config('database.connections.mysql');
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $cfg['host'], $cfg['port'], $cfg['database']);
        $holder = new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $rootPass = getenv('MYSQL_ROOT_PASSWORD');
        $observer = ($rootPass !== false && $rootPass !== '')
            ? new PDO($dsn, 'root', $rootPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])
            : new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $holder->beginTransaction();
        $stmt = $holder->prepare($lockSql);
        $stmt->execute($lockParams);
        $this->assertNotFalse($stmt->fetch());

        $lockWaiters = static function () use ($observer, $rootPass): int {
            $trxWaiters = (int) $observer->query("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->fetchColumn();
            $psWaiters = ($rootPass !== false && $rootPass !== '')
                ? (int) $observer->query('SELECT COUNT(DISTINCT REQUESTING_ENGINE_TRANSACTION_ID) FROM performance_schema.data_lock_waits')->fetchColumn()
                : 0;

            return max($trxWaiters, $psWaiters);
        };

        $workerScript = base_path('tests/Fixtures/opening-post-worker.php');
        $procs = [];
        $pipesList = [];
        $errorFiles = [];
        foreach ($jobs as $i => $job) {
            $errorFile = tmpfile();
            $this->assertIsResource($errorFile);
            $proc = proc_open(['php', $workerScript], [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => $errorFile,
            ], $pipes);
            $this->assertIsResource($proc);
            fwrite($pipes[0], json_encode($job, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $procs[$i] = $proc;
            $pipesList[$i] = $pipes;
            $errorFiles[$i] = $errorFile;
            if ($waitForFirstWorker && $i === 0) {
                $queuedBy = microtime(true) + 15.0;
                while ($lockWaiters() === 0 && microtime(true) < $queuedBy && proc_get_status($proc)['running']) {
                    usleep(50_000);
                }
            }
        }

        $targetCount = count($jobs);
        $observedWaiters = 0;
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $observedWaiters = max($observedWaiters, $lockWaiters());
            if ($observedWaiters >= $targetCount) {
                break;
            }
            $allDone = true;
            foreach ($procs as $proc) {
                if (proc_get_status($proc)['running']) {
                    $allDone = false;
                    break;
                }
            }
            if ($allDone) {
                break;
            }
            usleep(50_000);
        }

        if ($beforeUnlock) {
            $beforeUnlock($holder);
            $holder->commit();
        } else {
            $holder->rollBack();
        }

        $results = [];
        foreach ($procs as $i => $proc) {
            $stdout = stream_get_contents($pipesList[$i][1]);
            fclose($pipesList[$i][1]);
            $exit = proc_close($proc);
            rewind($errorFiles[$i]);
            $stderr = stream_get_contents($errorFiles[$i]);
            fclose($errorFiles[$i]);
            $this->assertSame(0, $exit, "Worker {$i} exited {$exit}: {$stderr} {$stdout}");
            $results[$i] = json_decode((string) $stdout, true, flags: JSON_THROW_ON_ERROR);
        }

        return [$results, $observedWaiters];
    }
}
