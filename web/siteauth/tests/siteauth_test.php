<?php
// php web/siteauth/tests/siteauth_test.php  (exit code 0 = all passed)
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) {
    global $failures;
    echo ($cond ? "ok   " : "FAIL ") . $what . "\n";
    if (!$cond) $failures++;
}

$state = sys_get_temp_dir() . '/siteauth-test-' . bin2hex(random_bytes(4));
$clock = 1000000;
$mail = [];
$config = [
    'site_name' => 'Test Site',
    'domain' => 'example.org',
    'users' => ['Singer@Example.org' => 'music user', 'dev@example.org' => ['webdev', 'music']],
    'sysadmins' => ['ken@example.org'],
    'state_dir' => $state,
    'roles_file' => testModel($state),
    'mailer' => function ($to, $subject, $body) use (&$mail) { $mail[] = [$to, $subject, $body]; return true; },
    'now' => function () use (&$clock) { return $clock; },
    'cookies' => [],
];
SiteAuth::boot($config);
$lastCode = function () use (&$mail) { preg_match('/(\d{6})/', end($mail)[2], $m); return $m[1]; };

check(SiteAuth::user() === null, 'nobody is signed in at first');
check(file_exists("$state/secret") && (fileperms("$state/secret") & 0077) === 0, 'signing key made, private');

// Unknown people get no mail, and the page can't tell them apart.
check(SiteAuth::sendCode('stranger@example.org') === 'ignored' && count($mail) === 0, 'no code for a stranger');
check(SiteAuth::sendCode('not an email') === 'ignored', 'garbage address ignored');

// Sign in with a code.
check(SiteAuth::sendCode('singer@example.org') === 'sent' && $mail[0][0] === 'singer@example.org', 'code mailed (address normalised)');
check(SiteAuth::sendCode('singer@example.org') === 'wait', 'no second code within a minute');
$code = $lastCode();
check(!SiteAuth::verifyCode('singer@example.org', '000000' === $code ? '111111' : '000000'), 'wrong code refused');
check(SiteAuth::verifyCode('singer@example.org', substr($code, 0, 3) . ' ' . substr($code, 3)), 'right code signs in (spaces ok)');
$u = SiteAuth::user();
check($u && $u['email'] === 'singer@example.org' && $u['roles'] === ['music'], 'alias "music user" is role music');
check(SiteAuth::can('music') && !SiteAuth::can('site.publish'), 'music user can listen, cannot publish');
check(!SiteAuth::verifyCode('singer@example.org', $code), 'a code works once');

// Tampered and expired sessions.
$good = SiteAuth::makeSession('singer@example.org');
$cfg2 = $config; $cfg2['cookies'] = ['__Host-siteauth' => substr($good, 0, -2) . 'xx'];
SiteAuth::boot($cfg2);
check(SiteAuth::user() === null, 'tampered cookie refused');
$cfg2['cookies'] = ['__Host-siteauth' => $good];
SiteAuth::boot($cfg2);
check(SiteAuth::user() !== null, 'same key across requests');
$clock += 31 * 86400;
SiteAuth::boot($cfg2);
check(SiteAuth::user() === null, 'session expires after 30 days');
$clock -= 31 * 86400;

// Removing someone from the config ends their session at once.
$cfg3 = $cfg2; $cfg3['users'] = ['dev@example.org' => 'webdev'];
SiteAuth::boot($cfg3);
check(SiteAuth::user() === null, 'removed user is signed out');

// Too many wrong guesses void the code.
SiteAuth::boot($config);
$clock += 120;
SiteAuth::sendCode('dev@example.org');
$code = $lastCode();
for ($i = 0; $i < 5; $i++) SiteAuth::verifyCode('dev@example.org', sprintf('%06d', ((int)$code + 1 + $i) % 1000000));
check(!SiteAuth::verifyCode('dev@example.org', $code), 'five wrong guesses void the code');

// Codes expire.
$clock += 120;
SiteAuth::sendCode('dev@example.org');
$code = $lastCode();
$clock += 601;
check(!SiteAuth::verifyCode('dev@example.org', $code), 'code expires after 10 minutes');

// Hourly cap.
$sent = 0;
for ($i = 0; $i < 8; $i++) { $clock += 61; if (SiteAuth::sendCode('dev@example.org') === 'sent') $sent++; }
check($sent < 8, 'at most five codes an hour');

// sysadmin holds every privilege.
$c = $config; $c['cookies'] = ['__Host-siteauth' => SiteAuth::makeSession('ken@example.org')];
SiteAuth::boot($c);
$all = ['music', 'emorph', 'member', 'site.chat', 'site.preview', 'site.publish', 'users.manage'];
check(array_reduce($all, function ($ok, $p) { return $ok && SiteAuth::can($p); }, true), 'sysadmin can do everything');
$c['cookies'] = ['__Host-siteauth' => SiteAuth::makeSession('dev@example.org')];
SiteAuth::boot($c);
check(SiteAuth::can('site.publish') && SiteAuth::can('music') && !SiteAuth::can('users.manage'), 'webdev + music');
check(!SiteAuth::can('member'), 'member is only for those given it');

// Config errors fail loudly.
$bad = $config; $bad['users'] = ['x@example.org' => 'pope'];
try { SiteAuth::boot($bad); check(false, 'unknown role refused'); } catch (SiteAuthError $e) { check(true, 'unknown role refused'); }

// Redirect targets stay on this site.
foreach (['//evil.com/x', '/\\evil.com', 'https://evil.com', "/ok\r\nX: y", ''] as $n) {
    check(SiteAuth::safeNext($n) === '/', 'next ' . json_encode($n) . ' -> /');
}
check(SiteAuth::safeNext('/hinarios/?id=1851') === '/hinarios/?id=1851', 'next keeps a local path');

// File resolution never leaves the root.
$root = "$state/files";
mkdir("$root/audio", 0700, true);
file_put_contents("$root/a.json", '{}');
file_put_contents("$root/audio/x.mp3", 'mp3');
file_put_contents("$root/.hidden", 'no');
file_put_contents("$state/outside", 'no');
check(SiteAuth::resolve($root, 'a.json') === realpath("$root/a.json"), 'file in root resolves');
check(SiteAuth::resolve($root, 'audio/x.mp3') !== null, 'nested file resolves');
foreach (['../outside', 'audio/../../outside', '%2e%2e/outside', '.hidden', '', 'audio', "a.json\0"] as $bad) {
    check(SiteAuth::resolve($root, $bad) === null, 'refuses ' . json_encode($bad));
}
symlink("$state/outside", "$root/link");
check(SiteAuth::resolve($root, 'link') === null, 'symlink out of root refused');

exec('rm -rf ' . escapeshellarg($state));
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
