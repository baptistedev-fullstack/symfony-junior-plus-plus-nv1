<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;

/**
 * Une requête à l'API jouée dans un autre processus PHP (concurrent-request.php), avec sa propre connexion à la base :
 * elle peut attendre un verrou que le test tient, ce qu'un seul processus ne saurait pas montrer.
 * Reprise de Junior-Nv5 (tests/Library/ConcurrentRequest.php), sans jeton imposé, et capable d'attendre plusieurs sessions.
 */
final class ConcurrentRequest
{
    /**
     * Sessions qui attendent un verrou tenu par la session du test, directement ou derrière une autre session qui
     * l'attend déjà : deux requêtes qui veulent la même ligne font la queue l'une derrière l'autre, et seule la
     * première est bloquée par le test lui-même. pg_locks, et non pg_stat_activity : celle-ci est figée pour toute
     * la transaction du test, qui ne verrait jamais les processus arriver.
     */
    private const string BLOCKED_SESSIONS = <<<'SQL'
        WITH RECURSIVE blocked(pid) AS (
            SELECT pid FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
            UNION
            SELECT waiting.pid FROM pg_locks waiting JOIN blocked ON blocked.pid = ANY(pg_blocking_pids(waiting.pid))
            WHERE NOT waiting.granted
        )
        SELECT COUNT(DISTINCT pid) FROM blocked
        SQL;

    /**
     * @param resource $process
     * @param resource $stdout
     * @param resource $stderr
     */
    private function __construct(private $process, private $stdout, private $stderr)
    {
    }

    /**
     * @param array<mixed>|null $json corps JSON
     * @param string|null       $jwt  JWT envoyé dans l'en-tête Authorization
     */
    public static function start(string $method, string $path, ?array $json = null, ?string $jwt = null): self
    {
        $process = proc_open(
            [\PHP_BINARY, __DIR__.'/concurrent-request.php', $method, $path, null === $json ? '' : json_encode($json, \JSON_THROW_ON_ERROR), $jwt ?? ''],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 2),
            ['APP_ENV' => 'test'] + getenv(),
        );
        Assert::assertIsResource($process);

        return new self($process, $pipes[1], $pipes[2]);
    }

    /**
     * Vrai dès qu'une session attend un verrou tenu par $connection, tant que le processus tourne (10 s au plus).
     */
    public function waitsForALock(Connection $connection): bool
    {
        return self::waitForBlockedSessions($connection, 1, $this);
    }

    /**
     * Vrai dès que $count sessions attendent derrière $connection (10 s au plus).
     */
    public static function waitForBlockedSessions(Connection $connection, int $count, self ...$requests): bool
    {
        for ($i = 0; $i < 200; ++$i) {
            foreach ($requests as $request) {
                if (!proc_get_status($request->process)['running']) {
                    return false;
                }
            }
            if ((int) $connection->fetchOne(self::BLOCKED_SESSIONS) >= $count) {
                return true;
            }
            usleep(50_000);
        }

        return false;
    }

    /**
     * @return array{int, array<mixed>} statut HTTP et corps décodé
     */
    public function finish(): array
    {
        $output = (string) stream_get_contents($this->stdout);
        $errors = (string) stream_get_contents($this->stderr);
        fclose($this->stdout);
        fclose($this->stderr);
        proc_close($this->process);

        $result = json_decode($output, true);
        Assert::assertIsArray($result, 'Sortie du processus : '.$output.$errors);
        Assert::assertIsInt($result['status'] ?? null);
        Assert::assertIsArray($result['body'] ?? []);

        return [$result['status'], $result['body'] ?? []];
    }
}
