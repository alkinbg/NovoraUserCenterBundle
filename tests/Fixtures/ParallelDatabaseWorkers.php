<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

/** Separate PHP processes, with an explicit barrier before the contested operation. */
final class ParallelDatabaseWorkers
{
    /** @return list<int> */
    public static function run(string $scenario, int $now, int $count = 8): array
    {
        if ($count < 2 || $count > 16) {
            throw new \InvalidArgumentException('Invalid fixture worker count.');
        }
        $workers = [];
        $deadline = microtime(true) + 60;
        try {
            for ($i = 0; $i < $count; ++$i) {
                $error = tmpfile();
                if (false === $error) {
                    throw new \RuntimeException('Cannot allocate worker stderr.');
                }
                $process = proc_open([PHP_BINARY, dirname(__DIR__).'/database-worker.php', $scenario, (string) $i, (string) $now], [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => $error,
                ], $pipes);
                if (!is_resource($process)) {
                    fclose($error);

                    throw new \RuntimeException('Cannot start database fixture worker.');
                }
                stream_set_blocking($pipes[1], false);
                $workers[] = ['process' => $process, 'input' => $pipes[0], 'output' => $pipes[1], 'error' => $error, 'buffer' => '', 'exit' => null];
            }
            do {
                $ready = true;
                foreach ($workers as &$worker) {
                    $worker['buffer'] .= stream_get_contents($worker['output']);
                    if (!str_starts_with($worker['buffer'], "ready\n")) {
                        $ready = false;
                        $status = proc_get_status($worker['process']);
                        if (!$status['running']) {
                            $worker['exit'] = $status['exitcode'];

                            throw new \RuntimeException('Database worker stopped before the barrier.');
                        }
                    }
                }
                unset($worker);
                if (!$ready) {
                    self::wait($deadline);
                }
            } while (!$ready);
            foreach ($workers as &$worker) {
                if (1 !== fwrite($worker['input'], "\n")) {
                    throw new \RuntimeException('Cannot release database worker.');
                }
                fclose($worker['input']);
            }
            unset($worker);

            do {
                $running = false;
                foreach ($workers as &$worker) {
                    $worker['buffer'] .= stream_get_contents($worker['output']);
                    if (null === $worker['exit']) {
                        $status = proc_get_status($worker['process']);
                        if ($status['running']) {
                            $running = true;
                        } else {
                            $worker['exit'] = $status['exitcode'];
                        }
                    }
                }
                unset($worker);
                if ($running) {
                    self::wait($deadline);
                }
            } while ($running);

            $results = [];
            foreach ($workers as $worker) {
                $output = $worker['buffer'].stream_get_contents($worker['output']);
                if (0 !== $worker['exit'] || !preg_match('/\Aready\n([01])\n\z/', $output, $matches)) {
                    // Output contains only synthetic scenario state. Do not
                    // include arbitrary exception messages or credentials.
                    rewind($worker['error']);
                    $diagnostic = stream_get_contents($worker['error']);
                    if (!preg_match('/\A[A-Za-z0-9_\\\\]+\n\z/', $diagnostic)) {
                        $diagnostic = 'unclassified';
                    }

                    throw new \RuntimeException('Database worker failed: '.$scenario.' ('.trim($diagnostic).').');
                }
                $results[] = (int) $matches[1];
            }

            return $results;
        } finally {
            unset($worker);
            foreach ($workers as $worker) {
                if (is_resource($worker['input'])) {
                    fclose($worker['input']);
                }
                if (null === $worker['exit'] && proc_get_status($worker['process'])['running']) {
                    proc_terminate($worker['process'], 9);
                }
                fclose($worker['output']);
                fclose($worker['error']);
                proc_close($worker['process']);
            }
        }
    }

    private static function wait(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            throw new \RuntimeException('Timed out waiting for independent database workers.');
        }
        usleep(10000);
    }
}
