<?php
/**
 * accounts - a site's account records: one SQLite file beside the site, outside its web root.
 *
 * Each person has an account with an id that never changes, one or more addresses, and the roles they were given. The
 * sign-in (web/siteauth) doesn't know this file: lists() gives it the users and more_emails its config takes.
 *
 * The file starts from a list the site already had: email => {name, email, about, at, status: pending | approved |
 * declined, decided_at, notified, also: [more addresses of the same account]}. sync() makes the records say what that
 * list says, all of it or nothing, as often as it is called; requests() gives the same list back. So a site can keep the
 * records beside its list first, then let the records be in charge with the same code.
 *
 * What people prove to the sign-in themselves (addresses they added on /auth/, passkeys) stays with the sign-in.
 * Anything wrong with the file is an AccountsError; it is never taken for an empty one. PHP 7.4, SQLite 3.24 or later.
 */

final class AccountsError extends RuntimeException {}

final class Accounts
{
    const LAYOUT = 1;              // PRAGMA user_version of a file this code reads

    /** @var PDO */
    private $db;
    /** @var bool */
    private $inside = false;       // a transaction

    /** Starts an empty file. Only ever asked for by name: a file that should be there and isn't is an error (open()). */
    public static function create($file)
    {
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0700, true)) throw new AccountsError('cannot make the folder of the accounts file');
        $new = $file . '.' . bin2hex(random_bytes(4));
        try {
            touch($new);
            chmod($new, 0600);
            $schema = @file_get_contents(__DIR__ . '/schema.sql');
            if (!$schema) throw new AccountsError('schema.sql cannot be read');
            $db = self::connect($new);
            $db->exec($schema . 'PRAGMA user_version = ' . self::LAYOUT);
            $db = null;                        // closed, so the file is whole
            if (!@link($new, $file)) throw new AccountsError('there is an accounts file already, or it cannot be made');
        } catch (PDOException $e) {
            throw new AccountsError('the accounts file cannot be made: ' . $e->getMessage());
        } finally {
            @unlink($new);
        }
        return self::open($file);
    }

    public static function open($file)
    {
        if (!is_file($file)) throw new AccountsError('the accounts file is missing');
        $a = new self;
        try {
            $a->db = self::connect($file);
            $layout = (int)$a->db->query('PRAGMA user_version')->fetchColumn();
        } catch (PDOException $e) {
            throw new AccountsError('the accounts file cannot be read: ' . $e->getMessage());
        }
        if ($layout !== self::LAYOUT) throw new AccountsError("the accounts file has layout $layout; this code knows " . self::LAYOUT);
        return $a;
    }

    private static function connect($file)
    {
        $db = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE]);        // never makes a file by itself
        $db->exec('PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON; PRAGMA synchronous = FULL');
        return $db;
    }

    /** All the rows at once: a damaged page can show up at any of them, and is this class's error there too. */
    private function q($sql, array $args = [])
    {
        try {
            $st = $this->db->prepare($sql);
            $st->execute($args);
            return $st->fetchAll();
        } catch (PDOException $e) {
            throw new AccountsError('the accounts file: ' . $e->getMessage());
        }
    }

    /** $fn() in one transaction: all of it, or nothing if it throws. Changes are made one at a time; readers see the file as it is at one moment. */
    private function transaction($begin, callable $fn)
    {
        if ($this->inside) return $fn();
        $this->q($begin);
        $this->inside = true;
        try {
            $answer = $fn();
            $this->q('COMMIT');
            return $answer;
        } catch (Throwable $e) {
            try { $this->db->exec('ROLLBACK'); } catch (PDOException $gone) { /* a failed commit has ended it already */ }
            throw $e;
        } finally {
            $this->inside = false;
        }
    }

    private function change(callable $fn) { return $this->transaction('BEGIN IMMEDIATE', $fn); }

    // ------------------------------------------------------------------
    // What the sign-in takes

    /**
     * ['users' => main address => [roles], 'more_emails' => main address => [the others]], for siteauth's config. Without
     * the addresses the site's config file gives itself.
     */
    public function lists()
    {
        return $this->transaction('BEGIN', function () {
            return $this->give("a.status = 'open' AND (g.until IS NULL OR g.until > ?)", [gmdate('c')]);
        });
    }

    /** The lists, from the roles that $which picks. */
    private function give($which, array $args)
    {
        $users = $more = [];
        foreach ($this->q("SELECT a.data_key, g.role FROM grants g JOIN accounts a ON a.id = g.account WHERE $which ORDER BY g.rowid", $args) as $r) {
            if (!in_array($r['role'], $users[$r['data_key']] ?? [], true)) $users[$r['data_key']][] = $r['role'];
        }
        foreach ($this->q("SELECT a.data_key, d.email FROM addresses d JOIN accounts a ON a.id = d.account WHERE d.main = 0 AND d.source = 'request' ORDER BY d.rowid") as $r) {
            if (isset($users[$r['data_key']])) $more[$r['data_key']][] = $r['email'];
        }
        return ['users' => $users, 'more_emails' => $more];
    }

    // ------------------------------------------------------------------
    // The list

    /** The list of one product's requests, as sync() took it. */
    public function requests($product)
    {
        return $this->transaction('BEGIN', function () use ($product) {
            $also = $list = [];
            foreach ($this->q("SELECT account, email FROM addresses WHERE main = 0 AND source = 'request' ORDER BY rowid") as $r) $also[$r['account']][] = $r['email'];
            foreach ($this->q('SELECT * FROM requests WHERE product = ? ORDER BY rowid', [$product]) as $r) {
                $list[$r['email']] = ['name' => $r['name'], 'email' => $r['email'], 'about' => $r['about'], 'at' => $r['at'], 'status' => $r['status'],
                    'decided_at' => $r['decided_at'], 'notified' => $r['notified']] + (isset($also[$r['account']]) ? ['also' => $also[$r['account']]] : []);
            }
            return $list;
        });
    }

    /**
     * Changes one product's list: $fn(the list now) => [the new list, answer]. $people and $expect: see sync(). $last() runs
     * when all is checked and nothing is final yet; what it throws undoes the change.
     */
    public function update($product, $role, callable $fn, array $people, callable $expect, $who, callable $last = null)
    {
        return $this->change(function () use ($product, $role, $fn, $people, $expect, $who, $last) {
            [$list, $answer] = $fn($this->requests($product));
            $this->put($product, $role, $list, $people, $expect($list), $who);
            if ($last) $last($list);
            return $answer;
        });
    }

    /**
     * Makes the records say what $list says: an account for everyone approved, with the role $role; the others as requests.
     * $people: [main address => [other addresses]] of those the site's config file names, who get an account but no role here.
     * $expect: what the sign-in gets from the list itself, as lists() gives it. Unless the records give exactly that, and
     * exactly the list, nothing is saved.
     */
    public function sync($product, $role, array $list, array $people, array $expect, $who)
    {
        $this->update($product, $role, function () use ($list) { return [$list, null]; }, $people, function () use ($expect) { return $expect; }, $who);
    }

    private function put($product, $role, array $list, array $people, array $expect, $who)
    {
        $now = gmdate('c');
        $ids = array_column($this->q('SELECT data_key, id FROM accounts'), 'id', 'data_key');
        $account = function ($main, $name, $at) use (&$ids, $now, $who) {
            if (!isset($ids[$main])) {
                $ids[$main] = bin2hex(random_bytes(8));
                $this->q('INSERT INTO accounts (id, data_key, name, created_at) VALUES (?, ?, ?, ?)', [$ids[$main], $main, $name, $at]);
                $this->log($now, $who, 'account made', $ids[$main], $main);
            }
            return $ids[$main];
        };
        $addresses = $grants = $requests = [];
        $give = function ($email, $id, $main, $source) use (&$addresses, $now) {
            if (isset($addresses[$email]) && $addresses[$email]['account'] !== $id) throw new AccountsError("$email is on two accounts");
            $addresses += [$email => ['account' => $id, 'main' => $main, 'source' => $source, 'added_at' => $now]];
        };
        foreach ($people as $main => $others) {
            $id = $account($main, '', $now);
            $give($main, $id, 1, 'config');
            foreach ($others as $e) $give($e, $id, 0, 'config');
        }
        $approved = array_filter($list, function ($r) { return $r['status'] === 'approved'; });
        foreach ($approved as $main => $r) {
            $id = $account($main, $r['name'], $r['at']);
            $give($main, $id, 1, 'request');
            foreach ($r['also'] ?? [] as $e) $give($e, $id, 0, 'request');
            $grants["$id $role"] = ['account' => $id, 'role' => $role, 'granted_by' => $who, 'at' => $r['decided_at'] ?? $r['at']];
        }
        foreach ($list as $main => $r) {
            if (!isset($approved[$main]) && !empty($r['also'])) {          // once approved: the account and its addresses stay, without a role
                $id = $account($main, $r['name'], $r['at']);
                foreach ($r['also'] as $e) $give($e, $id, 0, 'request');
            }
            $requests[$main] = ['name' => $r['name'], 'about' => $r['about'], 'at' => $r['at'], 'status' => $r['status'], 'decided_at' => $r['decided_at'],
                'notified' => $r['notified'], 'account' => isset($approved[$main]) || !empty($r['also']) ? $ids[$main] : null];
        }

        foreach ($ids as $main => $id) if (!isset($addresses[$main])) $give($main, $id, 1, 'request');     // an account keeps its main address, unless it is someone else's by now

        // Addresses go before they come: one may move from an account that lost its role to another.
        $had = array_column($this->q('SELECT email, account, main, source FROM addresses'), null, 'email');
        foreach ($had as $e => $r) {
            $w = $addresses[$e] ?? null;
            if ($w && [$w['account'], $w['main'], $w['source']] === [$r['account'], (int)$r['main'], $r['source']]) { unset($addresses[$e]); continue; }
            $this->q('DELETE FROM addresses WHERE email = ?', [$e]);
            $this->log($now, $who, 'address off', $r['account'], $e);
        }
        foreach ($addresses as $e => $w) {
            $this->q('INSERT INTO addresses (email, account, main, source, added_at) VALUES (?, ?, ?, ?, ?)', [$e, $w['account'], $w['main'], $w['source'], $w['added_at']]);
            $this->log($now, $who, 'address on', $w['account'], $e);
        }
        foreach ($this->q("SELECT account FROM grants WHERE source = 'request' AND role = ?", [$role]) as $r) {
            if (isset($grants["{$r['account']} $role"])) { unset($grants["{$r['account']} $role"]); continue; }
            $this->q("DELETE FROM grants WHERE account = ? AND role = ? AND source = 'request'", [$r['account'], $role]);
            $this->log($now, $who, 'role taken', $r['account'], $role);
        }
        foreach ($grants as $g) {
            $this->q("INSERT INTO grants (account, role, source, granted_by, at) VALUES (?, ?, 'request', ?, ?)", [$g['account'], $role, $g['granted_by'], $g['at']]);
            $this->log($now, $who, 'role given', $g['account'], $role);
        }
        $was = $this->q('SELECT * FROM requests WHERE product = ? ORDER BY rowid', [$product]);
        if ($was !== $this->rows($product, $requests)) {
            $this->q('DELETE FROM requests WHERE product = ?', [$product]);
            foreach ($this->rows($product, $requests) as $r) {
                $this->q('INSERT INTO requests (' . implode(', ', array_keys($r)) . ') VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', array_values($r));
            }
            $status = array_column($was, 'status', 'email');
            foreach ($requests as $e => $r) if (($status[$e] ?? null) !== $r['status']) $this->log($now, $who, "request {$r['status']}", $r['account'], $e);
        }

        $twice = $this->q("SELECT a.data_key FROM grants g JOIN accounts a ON a.id = g.account LEFT JOIN addresses d ON d.email = a.data_key AND d.account = a.id WHERE d.email IS NULL");
        if ($twice) throw new AccountsError("{$twice[0]['data_key']} has a role, but its main address is not its own");
        if (!self::same($this->requests($product), $list)) throw new AccountsError('the records do not give the same list back');
        if (self::sorted($this->give("g.source = 'request'", [])) !== self::sorted($expect)) throw new AccountsError('the records do not give the sign-in the same people, addresses and roles');
    }

    private function rows($product, array $requests)
    {
        $out = [];
        foreach ($requests as $e => $r) $out[] = ['product' => $product, 'email' => $e] + $r;
        return $out;
    }

    private function log($at, $who, $did, $account, $detail)
    {
        $this->q('INSERT INTO log (at, who, did, account, detail) VALUES (?, ?, ?, ?, ?)', [$at, $who, $did, $account, $detail]);
    }

    /** The same requests? No other addresses can be written as no "also" or an empty one. */
    private static function same(array $a, array $b)
    {
        $plain = function ($r) { if (empty($r['also'])) unset($r['also']); return $r; };
        return self::sorted(array_map($plain, $a)) === self::sorted(array_map($plain, $b));
    }

    /** The order of keys says nothing; the order of a person's addresses doesn't either. */
    private static function sorted(array $a)
    {
        foreach ($a as $k => $v) if (is_array($v)) $a[$k] = self::sorted($v);
        if (array_keys($a) === range(0, count($a) - 1)) sort($a); else ksort($a);
        return $a;
    }

    /** Does the product's list, kept elsewhere, say the same as the records? */
    public function agrees($product, array $list) { return self::same($this->requests($product), $list); }

    // ------------------------------------------------------------------
    // Its health, and a copy

    /** Throws unless the whole file is sound. */
    public function check()
    {
        $bad = $this->q('PRAGMA integrity_check')[0]['integrity_check'] ?? 'no answer';
        if ($bad !== 'ok') throw new AccountsError("the accounts file is damaged: $bad");
        if ($this->q('PRAGMA foreign_key_check')) throw new AccountsError('the accounts file has a row without its account');
    }

    /** A copy of $file as it is at one moment, made by SQLite itself, so a change being saved meanwhile can't spoil it. */
    public static function copy($file, $to)
    {
        self::open($file);                     // it is there, and of this layout
        $from = new SQLite3($file, SQLITE3_OPEN_READONLY);
        $from->enableExceptions(true);
        $from->busyTimeout(5000);
        $copy = new SQLite3($to);
        $copy->enableExceptions(true);
        if (!$from->backup($copy)) throw new AccountsError('the accounts file could not be copied');
        $copy->close();
        $from->close();
        self::open($to)->check();
    }
}
