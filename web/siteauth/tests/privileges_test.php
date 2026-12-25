<?php
// php web/siteauth/tests/privileges_test.php  (exit code 0 = all passed)
// Switching one's own privileges off and on: in the library, then over HTTP against php -S.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) {
    global $failures;
    echo ($cond ? "ok   " : "FAIL ") . $what . "\n";
    if (!$cond) $failures++;
}
function refused($f) { try { $f(); return false; } catch (SiteAuthError $e) { return true; } }

$state = sys_get_temp_dir() . '/siteauth-priv-' . bin2hex(random_bytes(4));
mkdir($state, 0700);
$clock = 1000000;
$config = [
    'site_name' => 'Test Site',
    'domain' => 'example.org',
    'users' => ['singer@example.org' => 'music', 'dev@example.org' => ['webdev', 'music']],
    'sysadmins' => ['ken@example.org'],
    'state_dir' => "$state/lib",
    'roles_file' => testModel($state),
    'now' => function () use (&$clock) { return $clock; },
    'cookies' => [],
];
$as = function ($token, $over = []) use ($config) { SiteAuth::boot($over + ['cookies' => ['__Host-siteauth' => $token]] + $config); };
$all = array_keys(json_decode(file_get_contents(__DIR__ . '/../roles.json'), true)['privileges']);
$b64 = function ($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); };
SiteAuth::boot($config);

// A sysadmin holds every privilege, and can switch off any of them.
$as(SiteAuth::makeSession('ken@example.org'));
check(array_column(SiteAuth::heldPrivileges(), 'key') === $all, 'a sysadmin is offered every privilege in roles.json');
check(array_filter(array_column(SiteAuth::heldPrivileges(), 'description')) == array_column(SiteAuth::heldPrivileges(), 'description'), 'each with its description');
SiteAuth::setPrivilegesOff(['site.publish', 'users.manage']);
$u = SiteAuth::user();
check(!SiteAuth::can('site.publish') && !SiteAuth::can('users.manage') && SiteAuth::can('music'), 'what is switched off is off, the rest stays');
check($u['privileges'] === array_values(array_diff($all, ['site.publish', 'users.manage'])), 'user() lists the same');
check($u['off'] === ['site.publish', 'users.manage'] && $u['roles'] === ['sysadmin'], 'and what is off; the role is still theirs');
SiteAuth::setPrivilegesOff($all);
check(SiteAuth::user()['privileges'] === [] && SiteAuth::user()['email'] === 'ken@example.org', 'everything off: still signed in');
check(count(SiteAuth::heldPrivileges()) === count($all) && !array_filter(array_column(SiteAuth::heldPrivileges(), 'on')), 'and every checkbox is still offered');
SiteAuth::setPrivilegesOff([]);
check(SiteAuth::user()['privileges'] === $all && SiteAuth::user()['off'] === [], 'all back on');

// Nobody can switch on, or name, what they don't hold.
$as(SiteAuth::makeSession('singer@example.org'));
check(array_column(SiteAuth::heldPrivileges(), 'key') === ['music'], 'a singer is offered only their own');
check(refused(function () { SiteAuth::setPrivilegesOff(['users.manage']); }), 'a privilege they do not hold is refused');
check(refused(function () { SiteAuth::setPrivilegesOff([['music']]); }), 'so is something that is not a name');
check(SiteAuth::user()['privileges'] === ['music'], 'and nothing changed');
$as(SiteAuth::makeSession('singer@example.org', ['users.manage', 'nonsense']));
check(SiteAuth::user()['privileges'] === ['music'] && SiteAuth::user()['off'] === [], 'an off list naming others adds nothing');
$as('');
check(refused(function () { SiteAuth::setPrivilegesOff([]); }) && SiteAuth::heldPrivileges() === [], 'signed out: nothing to switch');

// Tampering: the choice is inside the signed session.
$token = SiteAuth::makeSession('dev@example.org', ['site.publish']);
$as($token);
check(!SiteAuth::can('site.publish') && SiteAuth::can('site.chat'), 'the choice travels in the session');
list($payload, $sig) = explode('.', $token);
$data = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
foreach (['the off list emptied' => ['off' => []], 'an on list added' => ['on' => ['users.manage'], 'privileges' => ['users.manage']],
          'another email' => ['e' => 'ken@example.org']] as $what => $change) {
    $as($b64(json_encode($change + $data)) . '.' . $sig);
    check(SiteAuth::user() === null && !SiteAuth::can('users.manage'), "refused: $what");
}
$secret = file_get_contents("$state/lib/secret");
$sign = function ($d) use ($b64, $secret) { $p = $b64(json_encode($d)); return $p . '.' . $b64(hash_hmac('sha256', 'session|' . $p, $secret, true)); };
$as($sign(['off' => 'site.publish'] + $data));
check(SiteAuth::user() === null, 'an off that is not a list is no session, never "nothing off"');
$as($sign(array_diff_key($data, ['off' => 1])));
check(SiteAuth::can('site.publish'), 'a session from before this feature has everything on');

// The expiry stays; roles still rule; a new sign-in starts with everything on.
$first = SiteAuth::makeSession('dev@example.org');
$clock += 20 * 86400;
$jar = null;
$as($first);
SiteAuth::setPrivilegesOff(['music']);
check(!SiteAuth::can('music'), 'switched off on day 20');
$r = new ReflectionProperty('SiteAuth', 'cfg'); $r->setAccessible(true);
$later = $r->getValue()['cookies']['__Host-siteauth'];
$clock += 11 * 86400;
$as($later);
check(SiteAuth::user() === null, 'and it still ends 30 days after signing in');
$clock -= 11 * 86400;
$as(SiteAuth::makeSession('dev@example.org', ['music']), ['users' => ['dev@example.org' => 'music']]);
check(SiteAuth::user()['privileges'] === [], 'a role taken away does not come back');

// Over HTTP: me.php, the /auth/ form and a gated page.
$root = "$state/www";
mkdir("$root/auth", 0700, true);
$lib = var_export(realpath(__DIR__ . '/../siteauth.php'), true);
file_put_contents("$root/boot.php", "<?php require_once $lib; SiteAuth::boot(['site_name' => 'T', 'domain' => 'example.org', 'users' => ['singer@example.org' => 'music'],"
    . " 'sysadmins' => ['ken@example.org'], 'state_dir' => " . var_export("$state/http", true) . ", 'roles_file' => " . var_export($config['roles_file'], true) . ", 'cookie_secure' => false]);");
file_put_contents("$root/auth/me.php", '<?php require __DIR__ . "/../boot.php"; SiteAuth::handleMe();');
file_put_contents("$root/auth/index.php", '<?php require __DIR__ . "/../boot.php"; SiteAuth::handleLogin();');
file_put_contents("$root/gated.php", '<?php require __DIR__ . "/boot.php"; SiteAuth::requirePrivilege("music"); echo "the music";');
$s = stream_socket_server('tcp://127.0.0.1:0'); $addr = stream_socket_get_name($s, false); fclose($s);
$proc = proc_open([PHP_BINARY, '-S', $addr, '-t', $root], [1 => ['file', "$state/log", 'w'], 2 => ['file', "$state/log", 'w']], $pipes);
for ($i = 0; $i < 100 && !($c = @stream_socket_client("tcp://$addr")); $i++) usleep(50000);
$jar = [];
$http = function ($method, $path, $body = null, $headers = []) use ($addr, &$jar) {
    if ($jar) $headers[] = 'Cookie: ' . implode('; ', array_map(function ($k) use ($jar) { return "$k={$jar[$k]}"; }, array_keys($jar)));
    if ($body !== null && !preg_grep('/^Content-Type/', $headers)) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $out = file_get_contents("http://$addr$path", false, stream_context_create(['http' => ['method' => $method, 'header' => $headers,
        'content' => (string)$body, 'ignore_errors' => true, 'follow_location' => 0]]));
    $where = null;
    foreach ($http_response_header as $h) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $h, $m)) $jar[$m[1]] = $m[2];
        if (preg_match('/^Location: (.*)$/i', $h, $m)) $where = $m[1];
    }
    return [(int)explode(' ', $http_response_header[0])[1], $out, $where, json_decode($out, true)];
};
$json = function ($off, $csrf) use ($http) {
    return $http('POST', '/auth/me.php', json_encode(['off' => $off]), ['Content-Type: application/json', "X-SiteAuth-CSRF: $csrf"]);
};
check($http('GET', '/auth/me.php')[1] === 'null', 'me.php: signed out is null');
SiteAuth::boot(['state_dir' => "$state/http", 'cookie_secure' => false, 'cookies' => null, 'now' => null] + $config);
$jar = ['siteauth' => SiteAuth::makeSession('ken@example.org')];
$me = $http('GET', '/auth/me.php')[3];
check($me['privileges'] === $all && $me['off'] === [] && !isset($me['csrf']) && !isset($me['held']), 'me.php: who, privileges, off');
$held = $http('GET', '/auth/me.php?held=1')[3];
check(count($held['held']) === count($all) && $held['csrf'] === $jar['siteauth-csrf'], '?held=1 adds the checkboxes and the token');
check($json(['music'], 'wrong')[0] === 400 && $json(['music'], '')[0] === 400, 'a change without the token is refused');
check($http('POST', '/auth/me.php', '{"on":["music"]}', ['X-SiteAuth-CSRF: ' . $held['csrf']])[0] === 400, 'so is one without an off list');
check($http('GET', '/auth/me.php')[3]['privileges'] === $all, 'and nothing changed');
$r = $json($all, $held['csrf']);
check($r[0] === 200 && $r[3]['privileges'] === [] && count($r[3]['held']) === count($all), 'everything off');
check($http('GET', '/auth/me.php')[3]['privileges'] === [], 'on the next request too');
$r = $http('GET', '/gated.php?id=7');
check($r[0] === 403 && strpos($r[1], 'the music') === false && strpos($r[1], '/auth/?next=%2Fgated.php%3Fid%3D7#privileges') !== false,
    'the gated page is refused, and links to the checkboxes');
$r = $http('GET', '/auth/?next=/gated.php');
check($r[0] === 200 && substr_count($r[1], 'name="on[]"') === count($all) && strpos($r[1], ' checked') === false && strpos($r[1], 'logout.php') !== false,
    '/auth/ shows every checkbox, unticked, and Sign out');
$form = function ($on, $csrf, $shown = null) use ($http, $all) { return $http('POST', '/auth/', http_build_query(['csrf' => $csrf, 'next' => '/gated.php', 'privileges' => 1, 'on' => $on, 'shown' => $shown === null ? $all : $shown])); };
check($form(['music'], 'wrong')[0] === 200 && $http('GET', '/gated.php')[0] === 403, 'the form without its token changes nothing');
$r = $form(['music'], $jar['siteauth-csrf']);
check($r[0] === 303 && $r[2] === '/gated.php' && $http('GET', '/gated.php')[1] === 'the music', 'ticking it there brings the page back');
check($http('GET', '/auth/me.php')[3]['privileges'] === ['music'], 'and only that one');


// A page left open while a privilege was added: saving it says nothing about the new one.
$jar['siteauth'] = SiteAuth::makeSession('ken@example.org', ['emorph']);
$csrf = $http('GET', '/auth/me.php?held=1')[3]['csrf'];
$before = array_values(array_diff($all, ['member', 'emorph']));
$form(array_values(array_diff($before, ['music'])), $csrf, $before);
check($http('GET', '/auth/me.php')[3]['off'] === ['music', 'emorph'], 'a privilege the page did not show stays as it was, on or off');
$form(['music'], $csrf, []);
check($http('GET', '/auth/me.php')[3]['off'] === ['music', 'emorph'], 'a form that does not say what it showed changes nothing');

$jar = ['siteauth' => SiteAuth::makeSession('singer@example.org')];
$csrf = $http('GET', '/auth/me.php?held=1')[3]['csrf'];
$form(['music', 'users.manage'], $csrf);
check($http('GET', '/auth/me.php')[3]['privileges'] === ['music'], 'a singer ticking users.manage by hand gets nothing');
check($json(['users.manage'], $csrf)[0] === 400, 'nor may they name it');
$jar['siteauth'] .= 'x';
check($http('GET', '/auth/me.php')[1] === 'null' && $http('GET', '/gated.php')[0] === 302, 'a tampered session is signed out');

proc_terminate($proc);
exec('rm -rf ' . escapeshellarg($state));
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
