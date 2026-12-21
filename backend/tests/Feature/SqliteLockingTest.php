<?php

use Illuminate\Support\Facades\DB;

/*
 * B106: "database is locked" 500s under parallel writes. A deferred SQLite transaction that reads then writes (the
 * database cache store's counter update for the rate limiters, Conversation::send…) fails at once when another
 * request wrote in between: busy_timeout doesn't apply there. Transactions now start with BEGIN IMMEDIATE (PHP 8.4+),
 * so a second writer waits up to busy_timeout instead.
 */

/** A connection with the app's SQLite settings on a temporary database file (WAL needs a file, not :memory:). */
function sqliteFileConnection(string $name): string
{
    $path = tempnam(sys_get_temp_dir(), 'cf-lock-');
    config(["database.connections.$name" => array_merge(config('database.connections.sqlite'), ['database' => $path])]);
    DB::connection($name)->statement('create table counters (k text primary key, value integer)');
    DB::connection($name)->table('counters')->insert(['k' => 'x', 'value' => 0]);

    return $path;
}

function sqliteCleanup(string $name, string $path): void
{
    DB::purge($name);
    foreach ([$path, "$path-wal", "$path-shm"] as $file) {
        @unlink($file);
    }
}

it('runs SQLite in WAL mode with a busy timeout and immediate transactions (B106)', function () {
    $config = config('database.connections.sqlite');
    expect($config['transaction_mode'])->toBe('IMMEDIATE')
        ->and((int) $config['busy_timeout'])->toBeGreaterThanOrEqual(5000)
        ->and($config['journal_mode'])->toBe('wal');

    $path = sqliteFileConnection('lock_test');
    try {
        $db = DB::connection('lock_test');
        expect(strtolower((string) $db->selectOne('pragma journal_mode')->journal_mode))->toBe('wal')
            ->and((int) $db->selectOne('pragma busy_timeout')->timeout)->toBeGreaterThanOrEqual(5000);
    } finally {
        sqliteCleanup('lock_test', $path);
    }
});

it('takes the SQLite write lock when a transaction starts, so another writer waits instead of failing mid-way (B106)', function () {
    if (PHP_VERSION_ID < 80400) {
        $this->markTestSkipped('Laravel uses the transaction mode on PHP 8.4+ only (the rate limiters use the file store before).');
    }
    $path = sqliteFileConnection('lock_test');
    try {
        $other = new PDO('sqlite:'.$path);
        $other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $other->exec('PRAGMA busy_timeout = 0');

        DB::connection('lock_test')->transaction(function ($db) use ($other) {
            // Only a read so far: with a deferred transaction another connection could still write here, and this
            // transaction's later write would then fail with "database is locked".
            $value = (int) $db->table('counters')->where('k', 'x')->value('value');
            expect(fn () => $other->exec("update counters set value = 100 where k = 'x'"))
                ->toThrow(PDOException::class, 'database is locked');
            $db->table('counters')->where('k', 'x')->update(['value' => $value + 1]);
        });

        // Once committed, the other connection writes normally.
        $other->exec("update counters set value = value + 1 where k = 'x'");
        expect((int) DB::connection('lock_test')->table('counters')->value('value'))->toBe(2);
        $other = null;
    } finally {
        sqliteCleanup('lock_test', $path);
    }
});
