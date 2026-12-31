<?php

declare(strict_types=1);

namespace App;

use PDO;
use RuntimeException;

/**
 * What has to stay between two requests, in one SQLite file on this computer.
 *
 * Each sign-in, code and session is found by the hash of its secret, and encrypted with a key made from that secret. Only the client has the secret
 * (during a sign-in it is the `state` in the address of the browser), so the file alone opens nothing.
 *
 * What is kept belongs to the API it came from: with another TRADERSPOST_BASE_URL it is not found, so no token goes to the wrong server.
 *
 * @phpstan-type Kept array{registered: int, app: array<string, string>, data: array<string, string>}
 */
final class Store
{
    private readonly PDO $db;

    public function __construct(private readonly string $folder, private readonly string $api)
    {
        // Only for the user this server runs as.
        $before = umask(0077);

        try {
            if (! is_dir($folder) && ! @mkdir($folder, recursive: true) && ! is_dir($folder)) {
                throw new RuntimeException('The folder for the state cannot be made.');
            }

            $this->db = new PDO('sqlite:' . $folder . '/state.sqlite');
            $this->db->exec('CREATE TABLE IF NOT EXISTS registered (id INTEGER PRIMARY KEY, api TEXT, address TEXT, app TEXT, ends INTEGER)');
            $this->db->exec('CREATE TABLE IF NOT EXISTS kept (id TEXT PRIMARY KEY, registered INTEGER, sealed BLOB, ends INTEGER) WITHOUT ROWID');
        } finally {
            umask($before);
        }
    }

    /** @param array<string, string> $data */
    public function keep(string $kind, #[\SensitiveParameter] string $secret, int $registered, #[\SensitiveParameter] array $data, int $seconds): void
    {
        $this->run('INSERT INTO kept VALUES (?, ?, ?, ?)', [self::id($kind, $secret), $registered, self::seal($kind, $secret, $data), time() + $seconds]);
    }

    /** @return Kept|null */
    public function look(string $kind, #[\SensitiveParameter] string $secret): ?array
    {
        $row = $this->run(
            'SELECT registered, app, sealed FROM kept JOIN registered ON registered.id = kept.registered WHERE kept.id = ? AND kept.ends > ? AND api = ?',
            [self::id($kind, $secret), time(), $this->api],
        )[0] ?? null;

        if ($row === null) {
            return null;
        }

        $sealed = (string) $row['sealed'];
        $nonce  = substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $opened = sodium_crypto_secretbox_open(substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key($kind, $secret));

        return $opened === false ? null : ['registered' => (int) $row['registered'], 'app' => self::decode((string) $row['app']), 'data' => self::decode($opened)];
    }

    /**
     * Looks and removes. Of requests that come together only one gets it.
     *
     * @return Kept|null
     */
    public function take(string $kind, #[\SensitiveParameter] string $secret): ?array
    {
        $found = $this->look($kind, $secret);

        return $found !== null && $this->run('DELETE FROM kept WHERE id = ? RETURNING id', [self::id($kind, $secret)]) !== [] ? $found : null;
    }

    /** @param array<string, string> $data */
    public function change(string $kind, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] array $data): void
    {
        $this->run('UPDATE kept SET sealed = ? WHERE id = ?', [self::seal($kind, $secret, $data), self::id($kind, $secret)]);
    }

    /** @return array{id: int, app: array<string, string>}|null this server, as an app that TradersPost knows */
    public function registered(string $address): ?array
    {
        $row = $this->run('SELECT id, app FROM registered WHERE api = ? AND address = ? AND ends > ? ORDER BY id DESC', [$this->api, $address, time()])[0] ?? null;

        return $row === null ? null : ['id' => (int) $row['id'], 'app' => self::decode((string) $row['app'])];
    }

    /** @param array<string, string> $app */
    public function register(string $address, array $app, int $seconds): void
    {
        $this->run('INSERT INTO registered (api, address, app, ends) VALUES (?, ?, ?, ?)', [$this->api, $address, json_encode($app, JSON_THROW_ON_ERROR), time() + $seconds]);
    }

    public function stillRegistered(int $id, int $seconds): void
    {
        $this->run('UPDATE registered SET ends = ? WHERE id = ?', [time() + $seconds, $id]);
    }

    /**
     * One process at a time for the same thing. The lock is a file of its own, so the database is free meanwhile, and the system lets go of it when
     * a process dies.
     *
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     */
    public function locked(string $kind, #[\SensitiveParameter] string $secret, callable $do): mixed
    {
        $file = fopen($this->folder . '/' . $kind . '-' . self::id($kind, $secret) . '.lock', 'c');

        if ($file === false || ! flock($file, LOCK_EX)) {
            throw new RuntimeException('The lock cannot be taken.');
        }

        try {
            return $do();
        } finally {
            fclose($file);
        }
    }

    public function forgetOld(): void
    {
        $this->run('DELETE FROM kept WHERE ends <= ?', [time()]);
        $this->run('DELETE FROM registered WHERE ends <= ? AND id NOT IN (SELECT registered FROM kept)', [time()]);

        // A lock is made after its session, so when it is older than a session can be, that session is over.
        foreach (glob($this->folder . '/session-*.lock') ?: [] as $file) {
            if (@filemtime($file) < time() - Gate::SESSION_SECONDS) {
                @unlink($file);
            }
        }
    }

    /**
     * Each statement is committed when this returns.
     *
     * @param list<string|int> $values
     *
     * @return list<array<string, string|int>>
     */
    private function run(string $sql, #[\SensitiveParameter] array $values): array
    {
        $statement = $this->db->prepare($sql);

        foreach ($values as $at => $value) {
            $statement->bindValue($at + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $statement->execute();
        /** @var list<array<string, string|int>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    private static function id(string $kind, #[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $kind . ' ' . $secret);
    }

    /** Not the hash that is in the file. The secrets are long and random, so no slow hash is needed. */
    private static function key(string $kind, #[\SensitiveParameter] string $secret): string
    {
        return hash_hkdf('sha256', $secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'the key of a ' . $kind);
    }

    /** @param array<string, string> $data */
    private static function seal(string $kind, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] array $data): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return $nonce . sodium_crypto_secretbox(json_encode($data, JSON_THROW_ON_ERROR), $nonce, self::key($kind, $secret));
    }

    /** @return array<string, string> */
    private static function decode(#[\SensitiveParameter] string $json): array
    {
        /** @var array<string, string> $data */
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }
}
