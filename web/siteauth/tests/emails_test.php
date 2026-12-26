<?php
// php web/siteauth/tests/emails_test.php  (exit code 0 = all passed)
// One account, several addresses (more_emails). Its passkeys and Google: passkey_google_test.php.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) {
    global $failures;
    echo ($cond ? "ok   " : "FAIL ") . $what . "\n";
    if (!$cond) $failures++;
}

$state = sys_get_temp_dir() . '/siteauth-emails-test-' . bin2hex(random_bytes(4));
$clock = 1000000;
$mail = [];
$jar = [];
$config = [
    'site_name' => 'Test Site',
    'domain' => 'example.org',
    'users' => ['singer@example.org' => 'music', 'dev@example.org' => ['webdev', 'music']],
    'sysadmins' => ['ken@example.org'],
    'state_dir' => $state,
    'roles_file' => testModel($state),
    'mailer' => function ($to, $subject, $body) use (&$mail) { $mail[] = [$to, $body]; return true; },
    'now' => function () use (&$clock) { return $clock; },
    'cookies' => [],
];
$linked = ['more_emails' => ['Singer@example.org' => ['Singer@Home.example', 'singer@work.example'], 'ken@example.org' => 'ken@home.example']] + $config;
$signIn = function ($email) use (&$mail, &$clock) {
    $clock += 120;
    $n = count($mail);
    if (SiteAuth::sendCode($email) !== 'sent' || count($mail) !== $n + 1) return false;
    preg_match('/(\d{6})/', end($mail)[1], $m);
    return SiteAuth::verifyCode($email, $m[1]);
};
$as = function ($cfg, $token) { SiteAuth::boot(['cookies' => ['__Host-siteauth' => $token]] + $cfg); return SiteAuth::user(); };
$refused = function ($more, $names, $over = []) use ($config) {
    try { SiteAuth::boot(['more_emails' => $more] + $over + $config); } catch (SiteAuthError $e) {
        foreach ($names as $n) if (strpos($e->getMessage(), $n) === false) return false;
        return true;
    }
    return false;
};

// Before: an address nobody listed has no access. After: it is the account's.
SiteAuth::boot($config);
check(SiteAuth::sendCode('singer@home.example') === 'ignored' && !$mail, 'not listed: no code');
check(SiteAuth::accountOf('Singer@example.org') === 'singer@example.org' && SiteAuth::accountOf('singer@home.example') === null
    && SiteAuth::accountOf('nonsense') === null, 'accountOf without more_emails: the listed people, nobody else');

SiteAuth::boot($linked);
check($signIn(' SINGER@home.example'), 'a code signs in with a second address');
check(end($mail)[0] === 'singer@home.example', 'the code goes to the address typed, not to the main one');
$second = SiteAuth::user();
check($second['email'] === 'singer@example.org' && $second['signed_in_with'] === 'singer@home.example', 'it is the same account: email is the main address');
SiteAuth::boot($linked);
$signIn('singer@example.org');
$main = SiteAuth::user();
unset($second['signed_in_with'], $main['signed_in_with']);
check($main === $second && SiteAuth::can('music') && !SiteAuth::can('site.publish'), 'same roles and privileges either way');
check(SiteAuth::accountOf('singer@work.example') === 'singer@example.org', 'a third address too');
SiteAuth::boot($linked);
check($signIn('ken@home.example') && SiteAuth::can('users.manage') && SiteAuth::user()['email'] === 'ken@example.org', "a sysadmin's second address (one, not in a list)");

// A code belongs to the address it was mailed to.
SiteAuth::boot($linked);
$clock += 120;
SiteAuth::sendCode('singer@work.example');
preg_match('/(\d{6})/', end($mail)[1], $m);
check(!SiteAuth::verifyCode('singer@example.org', $m[1]) && SiteAuth::verifyCode('singer@work.example', $m[1]), "one address's code does not work for another");

// Sessions: old ones go on, switching privileges off keeps the address, unlinking ends what it brought.
$old = SiteAuth::makeSession('singer@example.org');
$home = SiteAuth::makeSession('singer@home.example');
$was = $as($config, $old);
$is = $as($linked, $old);
check($was !== null && $was === $is, 'linking addresses changes nothing for a session of the main address');
$as($linked, $home);
SiteAuth::setPrivilegesOff(['music']);
check(SiteAuth::user()['signed_in_with'] === 'singer@home.example' && SiteAuth::user()['off'] === ['music'], 'privileges can be switched off from a second address');
$gone = $linked;
$gone['more_emails'] = ['singer@example.org' => ['singer@work.example']];
check($as($gone, $home) === null && $as($gone, $old) !== null, 'an address taken off the account is signed out at once; the others stay');
check($as(['users' => ['dev@example.org' => 'webdev'], 'more_emails' => []] + $linked, $home) === null, 'so is every address of a removed person');
$swap = ['users' => ['singer@home.example' => 'music'], 'more_emails' => ['singer@home.example' => 'singer@example.org']] + $config;
check($as($swap, $old)['email'] === 'singer@home.example', 'the main address can change; both still sign in');

// Whose an address is, is never guessed.
check($refused(['singer@example.org' => ['x@home.example'], 'dev@example.org' => ['X@home.example']], ['x@home.example', 'singer@example.org', 'dev@example.org']),
    'the same address on two accounts is an error that names all three');
check($refused(['singer@example.org' => ['dev@example.org']], ['dev@example.org', 'singer@example.org']), 'an address with roles of its own is an error');
check($refused(['singer@example.org' => ['ken@example.org']], ['ken@example.org']), 'so is a sysadmin');
check($refused(['ken@example.org' => ['singer@example.org']], ['singer@example.org']), 'and a user given to a sysadmin');
check($refused(['singer@example.org' => ['singer@example.org']], ['singer@example.org']), 'and the main address itself');
check($refused(['singer@example.org' => ['x@home.example'], 'x@home.example' => ['y@home.example']], ['x@home.example']), 'no chains');
check($refused(['stranger@example.org' => ['x@home.example']], ['stranger@example.org']), 'addresses for someone who is not listed are an error');
check($refused(['singer@example.org' => ['not an address']], ['not an address']), 'so is something that is not an address');
check($refused('singer@home.example', ['more_emails']), 'and more_emails that is not a list');

// Over HTTP: /auth/ says which address it was, me.php carries both.
$_SERVER['REQUEST_METHOD'] = 'GET';
$render = function ($f) { ob_start(); $f(); return ob_get_clean(); };
$as($linked, $home);
$page = @$render(['SiteAuth', 'handleLogin']);
check(strpos($page, 'Signed in as <b>singer@example.org</b>, with singer@home.example (') !== false, '/auth/ names the account and the address used');
$me = json_decode(@$render(['SiteAuth', 'handleMe']), true);
check($me['email'] === 'singer@example.org' && $me['signed_in_with'] === 'singer@home.example', 'me.php too');
$as($linked, $old);
check(strpos(@$render(['SiteAuth', 'handleLogin']), 'Signed in as <b>singer@example.org</b> (') !== false, 'with the main address it reads as before');

exec('rm -rf ' . escapeshellarg($state));
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
