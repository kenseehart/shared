<?php
// php web/siteauth/tests/codes_test.php  (exit code 0 = all passed)
// The limits on a mailed code, also when requests come all at once (over HTTP, on php -S with many workers and a slow clock, which is read between reading a record and writing it), and
// what the page says. Mail goes to a file; nothing leaves this machine.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) { global $failures; echo ($cond ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$cond) $failures++; }

$tmp = sys_get_temp_dir() . '/siteauth-codes-' . bin2hex(random_bytes(4));
$state = "$tmp/state";
$clock = 1000000;
$mail = [];
$config = [
    'site_name' => 'Test Site', 'domain' => 'example.org', 'users' => [], 'sysadmins' => ['ken@example.org'],
    'state_dir' => $state, 'roles_file' => testModel($state), 'cookies' => [],
    'mailer' => function ($to, $subject, $body) use (&$mail) { $mail[] = $subject; return true; },
    'now' => function () use (&$clock) { return $clock; },
];
SiteAuth::boot($config);

// A guess that can't be counted isn't answered, not even the right one; nor is a code mailed that can't be stored.
SiteAuth::sendCode('ken@example.org');
$f = glob("$state/codes/*.json")[0];
$was = file_get_contents($f);
$full = function (callable $do) {                          // like a full disk: files can be made, but nothing fits in them
    $was = posix_getrlimit();
    $size = function ($kind) use ($was) { return $was["$kind filesize"] === 'unlimited' ? POSIX_RLIMIT_INFINITY : $was["$kind filesize"]; };
    pcntl_signal(SIGXFSZ, SIG_IGN);
    posix_setrlimit(POSIX_RLIMIT_FSIZE, 0, $size('hard'));
    try { $do(); return false; } catch (SiteAuthError $e) { return true; } finally { posix_setrlimit(POSIX_RLIMIT_FSIZE, $size('soft'), $size('hard')); }
};
$right = substr(end($mail), 0, 6);
check($full(function () use ($right) { SiteAuth::verifyCode('ken@example.org', $right); }) && SiteAuth::user() === null, 'with the disk full even the right code is not answered');
$clock += 120;
check($full(function () { SiteAuth::sendCode('ken@example.org'); }) && count($mail) === 1, 'and no code is mailed');
check(file_get_contents($f) === $was && !glob("$state/codes/*.json.????????"), 'the record is as it was, and no half-written file is left');
check(SiteAuth::verifyCode('ken@example.org', $right) && SiteAuth::user() !== null, 'with room again the code works');

// Over HTTP, many at once.
$www = "$tmp/www/auth";
mkdir($www, 0700, true);
$php = '<?php require ' . var_export(realpath(__DIR__ . '/../siteauth.php'), true) . '; SiteAuth::boot(' . var_export([
    'site_name' => 'Test Site', 'domain' => 'example.org', 'users' => [], 'sysadmins' => ['ken@example.org'],
    'state_dir' => "$tmp/state2", 'roles_file' => $config['roles_file'], 'cookie_secure' => false], true)
    . ' + ["now" => function () { usleep(5000); return time(); }, "mailer" => function ($t, $s) { file_put_contents(' . var_export("$tmp/mail", true) . ', substr($s, 0, 6) . "\n", FILE_APPEND | LOCK_EX); return true; }]); SiteAuth::handleLogin();';
file_put_contents("$www/index.php", $php);
$s = stream_socket_server('tcp://127.0.0.1:0'); $addr = stream_socket_get_name($s, false); fclose($s);
putenv('PHP_CLI_SERVER_WORKERS=16');
$proc = proc_open(['setsid', PHP_BINARY, '-d', "error_log=$tmp/errors", '-S', $addr, '-t', "$tmp/www"],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($proc, $tmp) {
    posix_kill(-proc_get_status($proc)['pid'], SIGTERM);  // the server and its workers
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 100 && !@stream_socket_client("tcp://$addr"); $i++) usleep(50000);

$token = str_repeat('ab', 16);
/** Sends all the forms at once; returns [[status, page], ...]. */
$post = function (array $forms) use ($addr, $token) {
    $m = curl_multi_init(); $hs = [];
    foreach ($forms as $f) {
        $h = curl_init("http://$addr/auth/index.php");
        curl_setopt_array($h, [CURLOPT_POSTFIELDS => http_build_query($f + ['csrf' => $token, 'next' => '/in']), CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "siteauth-csrf=$token"]);
        curl_multi_add_handle($m, $h); $hs[] = $h;
    }
    do { curl_multi_exec($m, $running); curl_multi_select($m, 0.05); } while ($running);
    return array_map(function ($h) { return [curl_getinfo($h, CURLINFO_RESPONSE_CODE), curl_multi_getcontent($h)]; }, $hs);
};
$codes = function () use ($tmp) { return is_file("$tmp/mail") ? file("$tmp/mail", FILE_IGNORE_NEW_LINES) : []; };
$rec = function () use ($tmp) { return json_decode(file_get_contents(glob("$tmp/state2/codes/*.json")[0]), true); };

$post([['csrf' => 'no', 'email' => '']]);                 // the site's first visit makes its key
$post(array_fill(0, 30, ['email' => 'ken@example.org']));
check(count($codes()) === 1 && count($rec()['sent']) === 1, '30 requests at once: one code mailed (' . count($codes()) . ')');
$code = (int)$codes()[0];
$form = function ($n) use ($code) { return ['email' => 'ken@example.org', 'code' => sprintf('%06d', ($code + $n) % 1000000)]; };
$in = function (array $answers) { return count(array_keys(array_column($answers, 0), 303, true)); };
check($in($post(array_fill(0, 30, $form(0)))) === 1, 'the right code 30 times at once signs in once');
unlink(glob("$tmp/state2/codes/*.json")[0]);
$post([['email' => 'ken@example.org']]);
$code = (int)$codes()[1];
$form = function ($n) use ($code) { return ['email' => 'ken@example.org', 'code' => sprintf('%06d', ($code + $n) % 1000000)]; };
$post(array_map($form, range(1, 100)));
check($rec()['tries'] === 5, '100 wrong guesses at once: five are counted, the rest refused');
check($in($post([$form(0)])) === 0, 'and then the right code is refused');

// The page tells nobody who has an account: the same answer, first time and again.
$say = function ($email) use ($post) {
    preg_match('/<p class="msg">(.*?)<\/p>/s', $post([['email' => $email]])[0][1], $m);
    return $m[1] ?? null;
};
check($say('ken@example.org') !== null && $say('ken@example.org') === $say('stranger@example.org'), 'someone with an account and a stranger are told the same');

// Without the form's token nothing is done.
$before = $rec();
$r = $post([['csrf' => 'no'] + $form(0)]);
check($r[0][0] === 200 && strpos($r[0][1], 'That form expired') !== false && $rec() === $before, 'a form without its token is refused');

$errors = is_file("$tmp/errors") ? preg_grep('/PHP (Fatal|Warning|Notice|Deprecated)|Uncaught/', file("$tmp/errors")) : [];
check(!$errors, 'no PHP errors' . ($errors ? ': ' . implode('', $errors) : ''));
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
