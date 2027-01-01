<?php
// php web/siteauth/tests/add_emails_test.php  (exit code 0 = all passed)
// People add more addresses to their own account (add_emails), over HTTP as a browser does it, on php -S.
// Mail goes to a file; nothing leaves this machine.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) { global $failures; echo ($cond ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$cond) $failures++; }

$tmp = sys_get_temp_dir() . '/siteauth-add-' . bin2hex(random_bytes(4));
$state = "$tmp/state";
$www = "$tmp/www";
mkdir("$www/auth", 0700, true);
$model = testModel($tmp);
$file = "$state/added-emails.json";
$config = ['site_name' => 'Test Site', 'domain' => 'example.org', 'users' => ['ann@example.org' => 'music', 'bob@example.org' => 'music'],
    'sysadmins' => ['ken@example.org'], 'more_emails' => ['bob@example.org' => ['bob@home.example']], 'add_emails' => true,
    'state_dir' => $state, 'roles_file' => $model, 'cookie_secure' => false];
$use = function (array $over = []) use ($config, $tmp) { file_put_contents("$tmp/config.json", json_encode($over + $config)); };
$use();
$clock = 1000000;
$tick = function ($s) use (&$clock, $tmp) { $clock += $s; file_put_contents("$tmp/clock", $clock); };
$tick(0);
file_put_contents("$www/auth/boot.php", '<?php require_once ' . var_export(realpath(__DIR__ . '/../siteauth.php'), true) . ';
$t = ' . var_export($tmp, true) . ';
SiteAuth::boot(json_decode(file_get_contents("$t/config.json"), true) + ["now" => function () use ($t) { return (int)file_get_contents("$t/clock"); },
  "mailer" => function ($to, $s, $b) use ($t) { if (is_file("$t/nomail-$to")) return false; usleep(2000); file_put_contents("$t/mail", json_encode([$to, $s, $b]) . "\n", FILE_APPEND | LOCK_EX); return true; }]);');
foreach (['index' => 'handleLogin', 'me' => 'handleMe', 'logout' => 'handleLogout'] as $f => $do) file_put_contents("$www/auth/$f.php", "<?php require __DIR__ . '/boot.php'; SiteAuth::$do();");

$s = stream_socket_server('tcp://127.0.0.1:0'); $addr = stream_socket_get_name($s, false); fclose($s);
putenv('PHP_CLI_SERVER_WORKERS=12');
$proc = proc_open(['setsid', PHP_BINARY, '-d', 'log_errors=1', '-d', "error_log=$tmp/errors", '-S', $addr, '-t', $www],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($proc, $tmp) {
    posix_kill(-proc_get_status($proc)['pid'], SIGTERM);  // the server and its workers
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 100 && !@stream_socket_client("tcp://$addr"); $i++) usleep(50000);

/** A browser with its cookies. post() sends many of the same form at once if $times > 1. */
final class Browser
{
    public $jar = [];
    private $addr;
    function __construct($addr, $session = null) { $this->addr = $addr; if ($session !== null) $this->jar['siteauth'] = $session; }
    function go($path, array $form = null, $times = 1)
    {
        $m = curl_multi_init(); $hs = []; $set = [];
        for ($i = 0; $i < $times; $i++) {
            $h = curl_init("http://{$this->addr}$path");
            $c = []; foreach ($this->jar as $k => $v) $c[] = "$k=$v";
            curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => implode('; ', $c), CURLOPT_HEADERFUNCTION => function ($h, $line) use (&$set) {
                if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $x)) $set[$x[1]] = $x[2];
                return strlen($line);
            }]);
            if ($form !== null) curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($form));
            curl_multi_add_handle($m, $h); $hs[] = $h;
        }
        do { curl_multi_exec($m, $running); curl_multi_select($m, 0.05); } while ($running);
        $this->jar = $set + $this->jar;
        $out = array_map(function ($h) { return ['code' => curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'to' => curl_getinfo($h, CURLINFO_REDIRECT_URL), 'body' => curl_multi_getcontent($h)]; }, $hs);
        return $times === 1 ? $out[0] : $out;
    }
    function me() { return json_decode($this->go('/auth/me.php')['body'], true); }
    function page() { return $this->go('/auth/index.php')['body']; }
    function post(array $form, $times = 1)
    {
        if (!isset($this->jar['siteauth-csrf'])) $this->page();
        return $this->go('/auth/index.php', $form + ['csrf' => $this->jar['siteauth-csrf'], 'next' => '/'], $times);
    }
}
$says = function ($r) { return preg_match('/<p class="msg">(.*?)<\/p>/s', $r['body'], $m) ? html_entity_decode($m[1], ENT_QUOTES) : ''; };
$mails = function ($to = null) use ($tmp) {
    $all = is_file("$tmp/mail") ? array_map('json_decode', file("$tmp/mail", FILE_IGNORE_NEW_LINES)) : [];
    return array_values(array_filter($all, function ($m) use ($to) { return $to === null || $m[0] === $to; }));
};
$code = function ($to) use ($mails) { $m = $mails($to); return $m && preg_match('/^ +(\d{6})$/m', end($m)[2], $x) ? $x[1] : null; };
$signIn = function ($email, $b = null) use ($addr, $code, $tick) {
    $tick(61);
    $b = $b ?? new Browser($addr);
    $b->post(['email' => $email]);
    $c = $code($email);
    return $c !== null && $b->post(['email' => $email, 'code' => $c])['code'] === 303 ? $b : null;
};
$ask = function ($b, $address) use ($tick) { $tick(61); return $b->post(['emails' => 'add', 'address' => $address]); };
$confirm = function ($b, $c, $times = 1) { return $b->post(['emails' => 'confirm', 'number' => $c], $times); };
$add = function ($b, $address) use ($ask, $confirm, $code) { $ask($b, $address); return $confirm($b, $code(strtolower(trim($address)))); };
$list = function () use ($file) { return is_file($file) ? json_decode(file_get_contents($file), true) : []; };
$make = function ($email, $off = [], $exp = null, $proof = 0) use ($config, &$clock) {
    SiteAuth::boot(['cookies' => [], 'now' => function () use (&$clock) { return $clock; }] + $config);
    return SiteAuth::makeSession($email, $off, $exp, $proof);
};

// A person adds an address.
$ann = $signIn('ann@example.org');
$p = $ann->page();
check(strpos($p, 'Your email addresses') !== false && strpos($p, 'Send it a code') !== false && strpos($p, 'bob@') === false, 'just signed in by code: the page lists her address and offers to add one');
$r = $ask($ann, ' Ann@Home.example ');
check(strpos($says($r), 'on its way to Ann@Home.example') !== false && strpos($r['body'], 'Code sent to ann@home.example') !== false && $list() === [], 'a code is mailed to the new address, and nothing is added yet');
check($signIn('ann@home.example') === null, 'nor does it sign in yet');
$c = $code('ann@home.example');
check(strpos($ann->page(), 'Code sent to ann@home.example') !== false, 'the page still waits for the code when it is opened again');
$wrong = $c === '000000' ? '111111' : '000000';
check(strpos($says($confirm($ann, $wrong)), "didn't work") !== false && $list() === [], 'a wrong code adds nothing');
check($says($confirm($ann, $c)) === 'ann@home.example now signs in to your account.', 'the right one adds it');
$m = $mails('ann@example.org');
check(strpos(end($m)[1], 'ann@home.example was added') !== false && strpos(end($m)[2], 'https://example.org/auth/') !== false, 'her main address is told');
$home = $signIn('ann@home.example');
$me = $home ? $home->me() : null;
check($me && $me['email'] === 'ann@example.org' && $me['signed_in_with'] === 'ann@home.example' && $me['roles'] === ['music'], 'it signs in to the same account, with the same role');
check(strpos($says($confirm($ann, $c)), "didn't work") !== false, 'the code works once');
check(strpos($says($ask($ann, 'ann@home.example')), 'already signs in to your account') !== false && strpos($says($ask($ann, 'nonsense')), 'not an email address') !== false, 'an address of hers, or something that is none, is said at once');

// It takes a recent proof.
$tick(900);
$p = $ann->page();
$was = $mails();
check(strpos($p, 'Send it a code') === false && strpos($p, 'first show that it') !== false && strpos($p, '>Remove</button></form>') === false, 'fifteen minutes later the page asks for a code first');
check(strpos($says($ask($ann, 'x@home.example')), 'First show') !== false && strpos($says($ann->post(['emails' => 'remove', 'address' => 'ann@home.example'])), 'First show') !== false
    && $mails() === $was && count($list()) === 1, 'and neither adding nor removing works without it');
$copied = new Browser($addr, $make('ann@example.org'));
check($copied->me()['email'] === 'ann@example.org' && strpos($says($ask($copied, 'thief@home.example')), 'First show') !== false, 'a sign-in with no proof in it (a passkey, or from before this existed) is not enough');
$copied->go('/auth/me.php?held=1');
check(strpos($says($ask($copied, 'thief@home.example')), 'First show') !== false, 'nor after it was used');
$t = json_decode($ann->go('/auth/me.php?held=1')['body'], true);
$ann->post(['privileges' => 1, 'shown' => ['music'], 'on' => []]);
check($ann->me()['off'] === ['music'] && strpos($says($ask($ann, 'x@home.example')), 'First show') !== false, 'switching a privilege off does not renew the proof');
$use(['session_renew' => true]);
$tick(2 * 86400); $old = $ann->jar['siteauth']; $ann->me();
check($ann->jar['siteauth'] !== $old && strpos($says($ask($ann, 'x@home.example')), 'First show') !== false, 'nor does the renewal of a visit');
$use();
$tick(61);
preg_match('/name="next" value="([^"]+#emails)"/', $ann->page(), $n);
$r = $ann->post(['email' => 'ann@example.org', 'next' => $n[1]]);
check(strpos($r['body'], 'Code sent to ann@example.org') !== false, "the page's own button mails one");
$r = $ann->post(['email' => 'ann@example.org', 'code' => $code('ann@example.org'), 'next' => $n[1]]);
check($r['code'] === 303 && substr($r['to'], -13) === '/auth/#emails' && strpos($ann->page(), 'Send it a code') !== false, 'which leads back to the addresses, now open for changes');
$r = $ann->post(['privileges' => 1, 'shown' => ['music'], 'on' => []]);
check($r['code'] === 303 && strpos($ann->page(), 'Send it a code') !== false, 'the checkboxes keep the proof, too');
$ann->post(['privileges' => 1, 'shown' => ['music'], 'on' => ['music']]);

// Someone else's address: the page can't tell, its mail does.
foreach (['bob@example.org' => "another person's", 'bob@home.example' => "another person's second", 'ken@example.org' => "the sysadmin's"] as $e => $whose) {
    $r = $ask($ann, $e); $m = $mails($e);
    $free = $ask($ann, 'free@home.example');
    $same = function ($r, $e) { return preg_replace('/"[0-9a-f]{32}"/', '', str_replace($e, '*', $r['body'])); };
    check($r['code'] === $free['code'] && $same($r, $e) === $same($free, 'free@home.example'), "$whose address gets the same page as a free one");
    check(strpos(end($m)[1], 'already has an account') !== false && !preg_match('/\d{6}/', end($m)[2] . end($m)[1]) && strpos(end($m)[2], 'ann@') === false, 'the mail there says why, with no code and no name');
    $tick(3600);
    $signIn('ann@example.org', $ann);
}
$ask($ann, 'bob@example.org');
$r1 = $confirm($ann, '123456'); $ask($ann, 'free@home.example'); $c = $code('free@home.example');
$r2 = $confirm($ann, $c === '123456' ? '654321' : '123456');
check($says($r1) === $says($r2) && count($list()) === 1, 'and a guessed code is answered the same for both');

// Two people ask for one address; the first to confirm has it. A code belongs to who asked.
$tick(3600);
$signIn('ann@example.org', $ann); $bob = $signIn('bob@example.org');
$ask($ann, 'shared@home.example'); $ca = $code('shared@home.example');
$bob->post(['emails' => 'add', 'address' => 'shared@home.example']); $cb = $code('shared@home.example');
check($ca === $cb || strpos($says($confirm($bob, $ca)), "didn't work") !== false, "one person's code does not work for another");
$confirm($ann, $ca);
check(strpos($says($confirm($bob, $cb)), 'already signs in to an account here') !== false && $list()['shared@home.example']['account'] === 'ann@example.org', 'an address confirmed twice is only the first one\'s');
check($signIn('shared@home.example')->me()['email'] === 'ann@example.org', 'and everyone still signs in');

// Limits: on guesses and on codes, also all at once, whatever address is asked for.
$tick(3600);
$signIn('ann@example.org', $ann);
$ask($ann, 'many@home.example'); $c = $code('many@home.example');
$confirm($ann, $c === '000000' ? '111111' : '000000', 40);
check(strpos($says($confirm($ann, $c)), "didn't work") !== false && !isset($list()['many@home.example']), 'after forty wrong guesses at once the right code is void');
$n = count($mails());
$tick(61);
$ann->post(['emails' => 'add', 'address' => 'many@home.example'], 20);
check(count($mails()) === $n + 1, 'twenty asks at once mail one code');
check(strpos($says($ann->post(['emails' => 'add', 'address' => 'other@home.example'])), 'one code a minute') !== false && count($mails()) === $n + 1, 'another address within the minute waits, too');
foreach (['a', 'b', 'c', 'd'] as $x) $last = $ask($ann, "$x@home.example");
check(strpos($says($last), 'five an hour') !== false && count($mails('d@home.example')) === 0 && count($mails('c@home.example')) === 1, 'five codes an hour for one account, over all addresses');
$ask($bob, 'late@home.example'); $c = $code('late@home.example'); $tick(601);
check($says($confirm($bob, $c)) === '' || strpos($says($confirm($bob, $c)), "didn't work") !== false, 'a code is over after ten minutes');

// Nothing changes untold.
$tick(3600);
$signIn('bob@example.org', $bob);
touch("$tmp/nomail-bob@example.org");
$was = $list();
$r = $add($bob, 'bob@work.example');
check(strpos($says($r), 'Nothing was changed') !== false && $list() === $was, 'if the main address can\'t be told, the address is not added');
unlink("$tmp/nomail-bob@example.org");
$add($bob, 'bob@work.example');
check(isset($list()['bob@work.example']), 'with the mail working it is');

// The most a person can add, also at once from two browsers.
$tick(3600);
foreach (['n1', 'n2', 'n3'] as $x) { $signIn('ann@example.org', $ann); $add($ann, "$x@home.example"); }
check(strpos($says($ask($ann, 'n4@home.example')), 'You can add 5') !== false, 'five addresses, no more');

// Removing.
$tick(3600);
$signIn('ann@example.org', $ann);
$home = $signIn('ann@home.example');
check(strpos($says($ann->post(['emails' => 'remove', 'address' => 'ann@example.org'])), 'not an address added') !== false
    && strpos($says($ann->post(['emails' => 'remove', 'address' => 'bob@work.example'])), 'not an address added') !== false && $list()['bob@work.example']['account'] !== null, "the main address can't be removed, nor another person's");
check(strpos($bob->page(), 'bob@home.example') !== false && strpos($says($bob->post(['emails' => 'remove', 'address' => 'bob@home.example'])), 'signs in') === false && $signIn('bob@home.example') !== null, "nor one that the config lists");
check($ann->go('/auth/index.php', ['csrf' => str_repeat('0', 32), 'emails' => 'remove', 'address' => 'ann@home.example'])['code'] === 200 && $home->me() !== null, 'without the form\'s token nothing happens');
$r = $ann->post(['emails' => 'remove', 'address' => 'ann@home.example']);
$m = $mails('ann@example.org');
check($says($r) === 'ann@home.example no longer signs in to your account.' && $home->me() === null && $ann->me() !== null && $signIn('ann@home.example') === null, 'a removed address is signed out at once and gets no code; she stays in');
check(strpos(end($m)[1], 'was removed') !== false, 'her main address is told');
$tick(3600);
$signIn('bob@example.org', $bob);
$add($bob, 'ann@home.example');
check($list()['ann@home.example']['account'] === 'bob@example.org' && $home->me() === null, 'when the address joins another account, the old sign-in stays ended');
check($signIn('ann@home.example')->me()['email'] === 'bob@example.org', 'a new one works');
$x = $signIn('bob@work.example');
$r = $x->post(['emails' => 'remove', 'address' => 'bob@work.example']);
check($says($r) === 'bob@work.example no longer signs in to your account.' && $x->me() === null && strpos($r['body'], 'Send me a code') !== false, 'removing the address one is signed in with signs out');

// What the config says goes first, and nothing a person added stops the site.
$shared = $signIn('shared@home.example');
$use(['users' => ['shared@home.example' => 'music'] + $config['users']]);
check($shared->me()['email'] === 'shared@home.example' && $ann->me()['email'] === 'ann@example.org', 'an added address that gets an account of its own in the config is that account');
$use(['more_emails' => ['bob@example.org' => ['shared@home.example']]]);
check($shared->me()['email'] === 'bob@example.org', 'or the account the config gives it to');
$use(['users' => ['bob@example.org' => 'music']]);
check($shared->me() === null && $ann->me() === null && $bob->me() !== null, 'a person taken off the list loses the added ones with it');
$use();
check($shared->me()['email'] === 'ann@example.org', 'and has them back with the account');
$use(['users' => ['shared@home.example' => 'music', 'bob@example.org' => 'music'], 'more_emails' => ['shared@home.example' => ['ann@example.org']]]);
check($signIn('n1@home.example')->me()['email'] === 'shared@home.example', 'the added ones follow when the config makes another address the main one');

// Off by default; a damaged file is an error.
$use(['add_emails' => false]);
check($shared->me() === null && $ann->me() !== null && strpos($ann->page(), 'Your email addresses') === false
    && strpos($says($ann->post(['emails' => 'add', 'address' => 'z@home.example'])), "doesn't let you") !== false, 'with add_emails off there are no added addresses, no section and no adding');
$use();
$was = file_get_contents($file);
foreach (['', '{"a', '{"nonsense":{"account":"ann@example.org","at":1}}', '{"q@home.example":{"at":1}}'] as $bad) {
    file_put_contents($file, $bad);
    check($ann->go('/auth/me.php')['code'] === 500 && file_get_contents($file) === $bad, 'a damaged list (' . ($bad === '' ? 'empty' : $bad) . ') stops the sign-in instead of losing addresses');
}
file_put_contents($file, $was);
check($ann->me() !== null, 'put right, it goes on');
check((fileperms($file) & 0777) === 0600 && !glob("$file.????????"), 'the list is for the site only, with no half-written copy left');

// For a site's admin page.
SiteAuth::boot(['cookies' => [], 'mailer' => function () { return true; }, 'now' => function () use (&$clock) { return $clock; }] + $config);
check(array_keys(SiteAuth::addedEmails('ann@example.org')) === ['shared@home.example', 'n1@home.example', 'n2@home.example', 'n3@home.example'] && SiteAuth::addedEmails('ken@example.org') === [], 'an admin page can list them');
SiteAuth::dropAddedEmail('ann@example.org', 'n3@home.example');
check(SiteAuth::accountOf('n3@home.example') === null && SiteAuth::accountOf('n2@home.example') === 'ann@example.org', 'and take one off');
$log = is_file("$tmp/errors") ? preg_grep('/SiteAuthError|could not be sent/', file("$tmp/errors"), PREG_GREP_INVERT) : [];
$log = preg_grep('/Warning|Notice|Deprecated|Fatal/', $log);
check(!preg_grep('/Warning|Notice|Deprecated/', $log), 'no PHP warnings');

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
