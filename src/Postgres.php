<?php

declare(strict_types=1);

namespace App;

use Amp\Postgres\PostgresByteA;
use Amp\Postgres\PostgresConfig;
use Amp\Postgres\PostgresConnectionPool;
use DateTimeImmutable;
use TradersPost\Relay\Store;

/**
 * Keeps the sign-ins in PostgreSQL. To keep them somewhere else, write the five functions of `Store` for it and give that in `bin/server.php`.
 *
 * Values and claims are in one table. What it gets is encrypted already. The times are those of the database, which all processes share.
 */
final readonly class Postgres implements Store
{
    private const int CONNECTIONS = 10;

    private PostgresConnectionPool $database;

    /** @param string $address such as `postgres://user:password@host:5432/name` */
    public function __construct(#[\SensitiveParameter] string $address)
    {
        $at = parse_url($address);

        if (! is_array($at) || ! in_array($at['scheme'] ?? '', ['postgres', 'postgresql'], true) || ! isset($at['host'])) {
            throw new \InvalidArgumentException('DATABASE_URL is an address such as postgres://user:password@host:5432/name.');
        }

        parse_str($at['query'] ?? '', $options);
        $this->database = new PostgresConnectionPool(new PostgresConfig(
            host: $at['host'],
            port: $at['port'] ?? PostgresConfig::DEFAULT_PORT,
            user: rawurldecode($at['user'] ?? '') ?: null,
            password: rawurldecode($at['pass'] ?? '') ?: null,
            database: rawurldecode(ltrim($at['path'] ?? '', '/')) ?: null,
            sslMode: is_string($options['sslmode'] ?? null) ? $options['sslmode'] : null,
        ), self::CONNECTIONS, resetConnections: false);
    }

    /** Makes the table. */
    public function open(): void
    {
        $transaction = $this->database->beginTransaction();
        // For processes that start at the same time.
        $transaction->query("SELECT pg_advisory_xact_lock(hashtext('traderspost_server'))");
        $transaction->query('CREATE TABLE IF NOT EXISTS traderspost_server (key text PRIMARY KEY, value bytea, holder text, ends timestamptz NOT NULL)');
        $transaction->query('CREATE INDEX IF NOT EXISTS traderspost_server_ends ON traderspost_server (ends)');
        $transaction->commit();
    }

    public function close(): void
    {
        $this->database->close();
    }

    public function get(string $key): ?string
    {
        $value = $this->first('SELECT value FROM traderspost_server WHERE key = ? AND ends > now()', [$key]);

        return is_string($value) ? $value : null;
    }

    public function put(string $key, string $value, DateTimeImmutable $ends): void
    {
        $this->database->query("DELETE FROM traderspost_server WHERE ends < now() - interval '1 minute'");
        $this->database->execute('
            INSERT INTO traderspost_server (key, value, ends) VALUES (?, ?, ?)
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, ends = EXCLUDED.ends', [$key, new PostgresByteA($value), $ends->format('Y-m-d H:i:s.uP')]);
    }

    public function delete(string $key): bool
    {
        return $this->first('DELETE FROM traderspost_server WHERE key = ? RETURNING ends > now()', [$key]) === true;
    }

    public function keys(string $prefix): array
    {
        $keys = [];

        foreach ($this->database->execute('SELECT key FROM traderspost_server WHERE starts_with(key, ?) AND ends > now()', [$prefix]) as $row) {
            $keys[] = is_string($row['key']) ? $row['key'] : '';
        }

        return $keys;
    }

    /** It is one statement, so that two processes cannot both get the key. */
    public function claim(string $key, string $holder, float $seconds): bool
    {
        return $this->first("
            INSERT INTO traderspost_server AS held (key, holder, ends) VALUES ('claim ' || ?::text, ?, now() + make_interval(secs => ?))
            ON CONFLICT (key) DO UPDATE SET holder = EXCLUDED.holder, ends = EXCLUDED.ends
            WHERE held.holder = EXCLUDED.holder OR held.ends <= now()
            RETURNING true", [$key, $holder, $seconds]) === true;
    }

    /**
     * The first column of the first row, or null.
     *
     * @param list<mixed> $with
     */
    private function first(string $query, array $with): mixed
    {
        foreach ($this->database->execute($query, $with) as $row) {
            return array_values($row)[0] ?? null;
        }

        return null;
    }
}
