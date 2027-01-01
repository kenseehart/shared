<?php
// php tests/ended_test.php   (exit code 0 = all passed)
// Signing out ends the sign-in on the server, in every copy of it, and nothing else.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$tmp = sys_get_temp_dir() . '/siteauth-' . bin2hex(random_bytes(4));
$state = "$tmp/state";
$bad = 0;
function check($ok, $what) { global $bad; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $bad++; }

$clock = time();
$day = 86400;
$config = ['site_name' => 'Example', 'domain' => 'example.org', 'users' => ['singer@example.org' => 'music'], 'sysadmins' => ['ken@example.org'],
    'state_dir' => $state, 'roles_file' => testModel($tmp), 'google' => [], 'session_renew' => true,
    'now' => function () use (&$clock) { return $clock; }];
$as = function ($token) use (&$config) { SiteAuth::boot(['cookies' => $token === null ? [] : ['__Host-siteauth' => $token]] + $config); };
$in = function ($token) use ($as) { $as($token); return SiteAuth::user() !== null; };
$cookie = function () { $c = (new ReflectionClass('SiteAuth'))->getProperty('cfg'); $c->setAccessible(true); return $c->getValue()['cookies']['__Host-siteauth']; };

$renew = function () { $m = new ReflectionMethod('SiteAuth', 'renewSession'); $m->setAccessible(true); $m->invoke(null); };     // what me.php does

$as(null);
$one = SiteAuth::makeSession('ken@example.org');
$two = SiteAuth::makeSession('ken@example.org');        // his other browser
check($in($one) && $in($two), 'two browsers, signed in');
$as($one);
SiteAuth::setPrivilegesOff(['music']);
$changed = $cookie();
$clock += 2 * $day;
$as($changed);
$renew();
$renewed = $cookie();
check($renewed !== $changed && $changed !== $one && $in($renewed), 'the sign-in goes on through a changed privilege and a renewal');
$as($renewed);
SiteAuth::signOut();
check($cookie() === '' && SiteAuth::user() === null, 'signing out');
check(!$in($one) && !$in($changed) && !$in($renewed), 'ends every copy of that sign-in');
check($in($two), 'and no other browser\'s');

// A session from before sign-ins had a number goes on, and can be ended too.
$make = function ($data) use ($state) {
    $b = function ($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); };
    $p = $b(json_encode($data));
    return $p . '.' . $b(hash_hmac('sha256', 'session|' . $p, file_get_contents("$state/secret"), true));
};
$old = $make(['e' => 'singer@example.org', 'iat' => $clock - 5 * $day, 'exp' => $clock + 25 * $day]);
$other = $make(['e' => 'singer@example.org', 'iat' => $clock - 4 * $day, 'exp' => $clock + 26 * $day]);
check($in($old), 'an older session still signs in');
$renew();
$renewed = $cookie();
check($renewed !== $old && $in($renewed), 'and is renewed');
SiteAuth::signOut();
check(!$in($old) && !$in($renewed) && $in($other), 'signing out ends it and its renewal, not another old one');

// Signing in again ends what this browser had.
$code = null;
$config['mailer'] = function ($to, $subject) use (&$code) { $code = substr($subject, 0, 6); return true; };
$as($two);
SiteAuth::sendCode('singer@example.org');
SiteAuth::verifyCode('singer@example.org', $code);
check(SiteAuth::user()['email'] === 'singer@example.org' && !$in($two), 'signing in as someone else ends the sign-in before it');

// The marks are cleared once nothing they end could still be valid.
check(count(glob("$state/ended/*")) === 3, 'three sign-ins are marked as ended');
$clock += 32 * $day;
$as(null);
$last = SiteAuth::makeSession('ken@example.org');
$as($last);
SiteAuth::signOut();
check(count(glob("$state/ended/*")) === 1 && !$in($last), 'old marks are cleared, the new one counts');

// Where that can't be looked up, nobody is signed in, and nothing pretends to have ended.
$as(null);
$t = SiteAuth::makeSession('ken@example.org');
rename("$state/ended", "$tmp/away"); file_put_contents("$state/ended", '');
$was = ini_set('error_log', "$tmp/log");
check(!$in($t) && strpos(file_get_contents("$tmp/log"), 'no sign-in counts') !== false, 'the list of ended sign-ins can\'t be read: nobody is signed in, and the log says why');
try { SiteAuth::signOut(); $threw = false; } catch (SiteAuthError $e) { $threw = true; }
check($threw && $cookie() === '', 'signing out clears the browser and says it could not end it');
unlink("$state/ended"); rename("$tmp/away", "$state/ended");
check($in($t), 'readable again: signed in again');

exec('rm -rf ' . escapeshellarg($tmp));
echo $bad ? "\n$bad FAILED\n" : "\nall passed\n";
exit($bad ? 1 : 0);
