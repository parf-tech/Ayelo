<?php

namespace Tests\Concurrency;

use RuntimeException;

/**
 * Joue plusieurs requêtes HTTP au même instant, chacune dans son propre processus PHP, donc sur sa propre connexion
 * PostgreSQL : c'est la seule façon d'exercer verrous consultatifs, verrous de ligne et index uniques pour de vrai
 * (les tests Pest habituels tournent dans UNE transaction sur UNE connexion, où rien ne peut se chevaucher).
 *
 * Chaque enfant se prépare (voir worker.php) et le déclare ; une fois tous prêts, un fichier `go` les libère ensemble.
 */
final class ConcurrentRequests
{
    private const TIMEOUT_SECONDS = 120;

    /**
     * @param  list<array{method: string, uri: string, token: string, body?: array<string, mixed>}>  $jobs
     * @param  array<string, string>  $env  variables d'environnement ajoutées à celles du processus courant
     * @return list<array{status: int, body: mixed, retry_after: string|null, match_events: int, ms: float}>
     */
    public static function run(array $jobs, array $env): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ayelo-concurrence-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $base = array_filter(array_merge(getenv(), $_ENV), 'is_string');
        $children = [];

        try {
            foreach ($jobs as $i => $job) {
                file_put_contents("$dir/job-$i.json", json_encode($job, JSON_THROW_ON_ERROR));
                $process = proc_open(
                    [PHP_BINARY, __DIR__.'/worker.php'],
                    [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', "$dir/log-$i.txt", 'w'], 2 => ['redirect', 1]],
                    $pipes,
                    dirname(__DIR__, 2),
                    array_merge($base, $env, ['CONCURRENCY_DIR' => $dir, 'CONCURRENCY_INDEX' => (string) $i])
                );
                if (! is_resource($process)) {
                    throw new RuntimeException('Impossible de lancer un processus enfant.');
                }
                $children[$i] = $process;
            }

            self::waitUntil(fn () => count(glob("$dir/ready-*") ?: []) === count($jobs), $children, $dir, 'que les processus enfants soient prêts');

            // Libération : un seul fichier, vu par tous les enfants en moins d'une milliseconde.
            file_put_contents("$dir/go", '1');

            self::waitUntil(fn () => count(glob("$dir/result-*.json") ?: []) === count($jobs), $children, $dir, 'leurs résultats');

            $results = [];
            foreach (array_keys($jobs) as $i) {
                $results[] = json_decode((string) file_get_contents("$dir/result-$i.json"), true, 512, JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($children as $process) {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
            }
            foreach (glob("$dir/*") ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * Attend une condition ; échoue avec le journal des enfants si l'un d'eux meurt avant ou si le délai est dépassé.
     *
     * @param  array<int|string, resource>  $children
     */
    private static function waitUntil(callable $condition, array $children, string $dir, string $what): void
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;

        while (! $condition()) {
            foreach ($children as $i => $process) {
                $status = proc_get_status($process);
                $finished = ! $status['running'];
                if ($finished && $status['exitcode'] !== 0 && ! is_file("$dir/result-$i.json")) {
                    throw new RuntimeException("Le processus enfant $i s'est arrêté (code {$status['exitcode']}) :\n".self::log($dir, $i));
                }
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException("Délai dépassé en attendant $what.\n".implode("\n", array_map(fn ($i) => "--- enfant $i\n".self::log($dir, $i), array_keys($children))));
            }
            usleep(5_000);
        }
    }

    private static function log(string $dir, int|string $i): string
    {
        return (string) @file_get_contents("$dir/log-$i.txt");
    }
}
