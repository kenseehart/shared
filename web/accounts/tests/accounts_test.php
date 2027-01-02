<?php
// php web/accounts/tests/accounts_test.php  (exit code 0 = all passed). Made-up people; nothing leaves this machine.
require __DIR__ . '/../accounts.php';
require __DIR__ . '/../../siteauth/siteauth.php';
require __DIR__ . '/../../siteauth/tests/model.php';

$tmp = sys_get_temp_dir() . '/accounts-test-' . bin2hex(random_bytes(4));
if (($argv[1] ?? '') === 'many') {                         // one of several programs that save at once (below)
    for ($i = 0; $i < 10; $i++) {
        Accounts::open($argv[2])->update('emorph', 'emorph', function ($l) use ($argv, $i) { $r = asked("p$argv[3]-$i@x.example", 'approved'); $l[$r['email']] = $r; return [$l, null]; }, people(), 'gives', 'test');
        if (count(Accounts::open($argv[2])->lists()['users']) < $i + 1) exit(1);
    }
    exit(0);
}

$fails = 0;
function check($ok, $what) { global $fails; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $fails++; }
function refused(callable $fn, $why, $what) { try { $fn(); $m = 'nothing was refused'; } catch (AccountsError $e) { $m = $e->getMessage(); } check(strpos($m, $why) !== false, $what . (strpos($m, $why) !== false ? '' : ": $m")); }
function asked($email, $status, array $also = []) {
    return ['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'about' => "Hé, \"this\"\nand that", 'at' => '2026-12-01T00:00:00+00:00', 'status' => $status,
        'decided_at' => $status === 'pending' ? null : '2026-12-02T00:00:00+00:00', 'notified' => 'sent'] + ($also ? ['also' => $also] : []);
}
function byEmail(array $rows) { return array_column($rows, null, 'email'); }
/** What a site's own code makes of its list for the sign-in. */
function gives(array $list) {
    $g = ['users' => [], 'more_emails' => []];
    foreach ($list as $e => $r) if ($r['status'] === 'approved') { $g['users'][$e] = ['emorph']; if (!empty($r['also'])) $g['more_emails'][$e] = $r['also']; }
    return $g;
}
function people() { return ['ken@x.example' => ['ken@home.example', 'ken@work.example'], 'jeff@x.example' => []]; }
$sync = function (Accounts $a, array $list, $who = 'import') { $a->sync('emorph', 'emorph', $list, people(), gives($list), $who); };
mkdir($tmp, 0700);
register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
$db = function ($f) { $p = new PDO("sqlite:$f"); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); return $p; };
$rows = function ($f, $sql) use ($db) { return $db($f)->query($sql)->fetchAll(PDO::FETCH_NUM); };

$idOf = function ($main) use ($rows, &$f) { return $rows($f, "SELECT id FROM accounts WHERE data_key = '$main'")[0][0] ?? null; };

// Every kind of request there is: also one whose address is someone else's by now (dee), and a declined one with addresses (bob).
$list = byEmail([asked('ann@x.example', 'approved', ['ann@home.example', 'ann@work.example']), asked('bob@x.example', 'declined', ['bob@home.example']), asked('cat@x.example', 'pending'),
    asked('dee@x.example', 'declined'), asked('eve@x.example', 'approved', ['dee@x.example', 'bob@x.example']), asked('fay@x.example', 'approved')]);
$f = "$tmp/accounts.db";
$a = Accounts::create($f);
check((fileperms($f) & 0777) === 0600 && !glob("$f.*"), 'the file is private, and nothing else is left beside it');
$sync($a, $list);
check($a->requests('emorph') === $list, 'the list comes back out as it went in');

/** The sign-in with these lists: everyone and their roles, and whose each address is. */
$signIn = function (array $lists) use ($tmp) {
    SiteAuth::boot($lists + ['site_name' => 'Test', 'domain' => 'example.org', 'state_dir' => "$tmp/state", 'roles_file' => testModel($tmp), 'sysadmins' => ['ken@x.example'], 'cookie_secure' => false]);
    $r = new ReflectionProperty('SiteAuth', 'cfg'); $r->setAccessible(true); $c = $r->getValue();
    ksort($c['people']); ksort($c['account_of']);
    return [$c['people'], $c['account_of']];
};
$music = function (array $lists) { foreach ($lists['users'] as $e => $r) $lists['users'][$e] = ['music']; return $lists; };      // a role the test's sign-in knows
$had = $signIn($music(gives($list)));
check($had === $signIn($music($a->lists())) && $had[1]['dee@x.example'] === 'eve@x.example' && count($had[1]) === 8, 'the sign-in gets the same people, roles and addresses from the records as from the list');
check(count($rows($f, 'SELECT 1 FROM accounts')) === 6, 'an account for the approved, the two from the config file, and the declined one with addresses');
check($rows($f, "SELECT email FROM addresses WHERE account = '{$idOf('ken@x.example')}' ORDER BY 1") === [['ken@home.example'], ['ken@work.example'], ['ken@x.example']] && !isset($a->lists()['users']['ken@x.example']),
    "the sysadmin's addresses are one account; the role stays in the config file");

$none = $list; $none['fay@x.example']['also'] = [];
$sync($a, $none);
check($a->requests('emorph') === $list, 'an empty list of other addresses is the same as none');

$all = 'SELECT id, data_key, created_at FROM accounts ORDER BY 2';
[$ids, $log] = [$rows($f, $all), $rows($f, 'SELECT * FROM log')];
$sync($a, $list);
check($ids === $rows($f, $all) && $log === $rows($f, 'SELECT * FROM log') && $a->requests('emorph') === $list, 'again, nothing changes and every id stays');

// What an admin does, through the list.
$do = function (callable $fn) use ($a) { return $a->update('emorph', 'emorph', $fn, people(), 'gives', 'ken@x.example'); };
$cat = $idOf('cat@x.example');
check($do(function ($l) { $l['cat@x.example']['status'] = 'approved'; $l['cat@x.example']['decided_at'] = '2027-01-02T00:00:00+00:00'; return [$l, 'yes']; }) === 'yes' && $cat === null
    && $a->lists()['users']['cat@x.example'] === ['emorph'], 'approving someone makes their account');
check(array_slice($rows($f, 'SELECT who, did, detail FROM log ORDER BY n'), count($log)) === [['ken@x.example', 'account made', 'cat@x.example'], ['ken@x.example', 'address on', 'cat@x.example'],
    ['ken@x.example', 'role given', 'emorph'], ['ken@x.example', 'request approved', 'cat@x.example']], 'the log says who did what');
$cat = $idOf('cat@x.example');
$do(function ($l) { $l['cat@x.example']['status'] = 'declined'; return [$l, null]; });
check(!isset($a->lists()['users']['cat@x.example']), 'declined, the role is gone');
$do(function ($l) { $l['cat@x.example']['status'] = 'approved'; return [$l, null]; });
check($idOf('cat@x.example') === $cat, 'approved again, the account has the id it had');
$do(function ($l) { $l['ann@x.example']['also'] = ['ann@work.example']; $l['fay@x.example']['also'] = ['ann@home.example']; return [$l, null]; });
check($a->lists()['more_emails'] === ['eve@x.example' => ['dee@x.example', 'bob@x.example'], 'ann@x.example' => ['ann@work.example'], 'fay@x.example' => ['ann@home.example']]
    || $signIn($music($a->lists()))[1]['ann@home.example'] === 'fay@x.example', 'an address can move to someone else in one change');

// A role given another way, ended or blocked. The list goes on without touching it.
$p = $db($f);
$p->exec("INSERT INTO grants VALUES ('$cat', 'music', 'hand', 'ken', '2027-01-01T00:00:00+00:00', NULL), ('$cat', 'tunes', 'plan', 'ken', '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00')");
$do(function ($l) { return [$l, null]; });
check($a->lists()['users']['cat@x.example'] === ['emorph', 'music'] && $a->agrees('emorph', $a->requests('emorph')) && !$a->agrees('emorph', $list), 'a role given by hand stays, one whose time is over does not count');
$p->exec("UPDATE accounts SET status = 'blocked' WHERE id = '$cat'");
check(!isset($a->lists()['users']['cat@x.example']), 'a blocked account has no access');
$do(function ($l) { return [$l, null]; });
check(!isset($a->lists()['users']['cat@x.example']) && isset($a->lists()['users']['ann@x.example']), 'and the list can still change meanwhile');
$p->exec("UPDATE accounts SET status = 'open'");

// All of it or nothing.
$was = [$a->requests('emorph'), $rows($f, $all), $rows($f, 'SELECT * FROM log')];
$same = function () use ($a, $was, $f, $rows, $all) { return $was === [$a->requests('emorph'), $rows($f, $all), $rows($f, 'SELECT * FROM log')]; };
refused(function () use ($do) { $do(function ($l) { $l['new@x.example'] = asked('new@x.example', 'approved'); $l['eve@x.example']['also'][] = 'ann@x.example'; return [$l, null]; }); }, 'on two accounts', 'an address on two accounts is refused');
refused(function () use ($do) { $do(function ($l) { $l['ken@home.example'] = asked('ken@home.example', 'approved'); return [$l, null]; }); }, 'on two accounts', "also one of the config file's");
refused(function () use ($a, $list) { $g = gives($list); unset($g['users']['fay@x.example']); $a->sync('emorph', 'emorph', $list, people(), $g, 'x'); }, 'same people', 'records that would not give the sign-in the same are refused');
refused(function () use ($a, $list) { $a->sync('emorph', 'emorph', ['ann@x.example' => $list['ann@x.example'] + ['more' => 1]], people(), gives(['ann@x.example' => $list['ann@x.example']]), 'x'); }, 'same list', 'a list with something the records do not hold is refused');
refused(function () use ($a, $was) { $a->update('emorph', 'emorph', function ($l) { unset($l['ann@x.example']); return [$l, null]; }, people(), 'gives', 'x', function () { throw new AccountsError('the disk is full'); }); }, 'disk is full', 'a last step that fails undoes it all');
refused(function () use ($sync, $a) { $sync($a, ['Ann@X.example' => asked('Ann@X.example', 'approved')]); }, 'CHECK', 'an address in capitals is refused');
check($same(), 'and after each of them nothing has changed');

// Many at once.
$m = "$tmp/many.db";
$sync(Accounts::create($m), []);
$ps = [];
for ($i = 0; $i < 6; $i++) $ps[] = proc_open([PHP_BINARY, __FILE__, 'many', $m, (string)$i], [1 => ['file', "$tmp/many.out", 'a'], 2 => ['file', "$tmp/many.out", 'a']], $pipes);
$codes = array_map('proc_close', $ps);
check($codes === array_fill(0, 6, 0) && count(Accounts::open($m)->lists()['users']) === 60 && filesize("$tmp/many.out") === 0, 'six programs saving and reading at once lose nothing');

// A copy, also while someone is saving; opened by another program than PHP.
Accounts::copy($f, "$tmp/copy.db");
check(Accounts::open("$tmp/copy.db")->requests('emorph') === $a->requests('emorph') && $rows("$tmp/copy.db", $all) === $rows($f, $all), 'a copy holds the same accounts');
exec('python3 -I -c ' . escapeshellarg('import sqlite3,sys; c=sqlite3.connect("file:"+sys.argv[1]+"?mode=ro",uri=True); print(c.execute("pragma integrity_check").fetchone()[0], c.execute("select count(*) from accounts").fetchone()[0])') . ' ' . escapeshellarg("$tmp/copy.db"), $out);
check($out === ['ok ' . count($rows($f, $all))], 'and opens in another program');

// What a backup fetches.
mkdir("$tmp/home/.siteauth/example.org", 0700, true);
copy($f, "$tmp/home/.siteauth/example.org/accounts.db");
file_put_contents("$tmp/home/.siteauth/example.org/passkeys.json", '{"k":1}');
file_put_contents("$tmp/home/.siteauth/example.org/key", 'secret');
$fetch = function ($domain) use ($tmp) { exec('TMPDIR=' . escapeshellarg($tmp) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../copy.php') . ' ' . escapeshellarg("$tmp/home") . " $domain .list/signups.json 2>/dev/null", $o, $code); return [$code, implode("\n", $o)]; };
[$code, $json] = $fetch('example.org');
$got = json_decode($json, true);
check($code === 0 && array_keys($got['files']) === ['.siteauth/example.org/accounts.db', '.siteauth/example.org/passkeys.json'] && $got['absent'] === ['.siteauth/example.org/added-emails.json', '.list/signups.json']
    && base64_decode($got['files']['.siteauth/example.org/passkeys.json']['base64']) === '{"k":1}', 'a backup gets the accounts and the passkeys, hears what is not there, and never the signing key');
file_put_contents("$tmp/fetched.db", base64_decode($got['files']['.siteauth/example.org/accounts.db']['base64']));
check(Accounts::open("$tmp/fetched.db")->lists() === $a->lists() && hash_file('sha256', "$tmp/fetched.db") === $got['files']['.siteauth/example.org/accounts.db']['sha256'], 'put back from that, the same people sign in');
check($fetch('example.net') === [1, ''], 'without an accounts file it fails and gives nothing');
mkdir("$tmp/home/.list/signups.json", 0700, true);
check($fetch('example.org') === [1, ''] && !glob("$tmp/accounts-copy-*"), 'also when one of the lists cannot be read; and no copy is left lying about');

// A file that is not as it should be is never an empty one.
refused(function () use ($tmp) { Accounts::open("$tmp/none.db"); }, 'missing', 'a missing file is an error');
check(!file_exists("$tmp/none.db"), 'and is not made');
refused(function () use ($f) { Accounts::create($f); }, 'already', 'a file that is there is never started again');
file_put_contents("$tmp/junk.db", str_repeat('junk', 2000));
refused(function () use ($tmp) { Accounts::open("$tmp/junk.db"); }, 'cannot be read', 'so is one that is no database');
file_put_contents("$tmp/empty.db", '');
refused(function () use ($tmp) { Accounts::open("$tmp/empty.db"); }, 'layout 0', 'an empty one');
copy($f, "$tmp/later.db"); $db("$tmp/later.db")->exec('PRAGMA user_version = 2');
refused(function () use ($tmp) { Accounts::open("$tmp/later.db"); }, 'layout 2', 'and one with a layout this code does not know');
$bytes = file_get_contents($m);
$pages = strlen($bytes) / 4096; $odd = []; $found = 0;
for ($i = 0; $i < $pages; $i++) {                        // one page after another damaged
    file_put_contents("$tmp/torn.db", substr_replace($bytes, str_repeat("\xff", 4096), $i * 4096, 4096));
    try { $t = Accounts::open("$tmp/torn.db"); $t->lists(); $t->requests('emorph'); $t->check(); } catch (AccountsError $e) { $found++; } catch (Throwable $e) { $odd[] = get_class($e); }
}
check(!$odd && $found === $pages, "a damaged one, whichever of its $pages pages it is");

echo $fails ? "\n$fails failed\n" : "\nall passed\n";
exit($fails ? 1 : 0);
