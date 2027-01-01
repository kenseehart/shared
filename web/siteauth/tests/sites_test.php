<?php
// php web/siteauth/tests/sites_test.php  (exit code 0 = all passed)
// Which privileges and roles belong to which website (roles.json, sites): a site lists only its own,
// what a role grants doesn't depend on it, and what the mapping leaves out is an error.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) {
    global $failures;
    echo ($cond ? "ok   " : "FAIL ") . $what . "\n";
    if (!$cond) $failures++;
}
/** The error's text, or null if $f ran. */
function refusal($f) { try { $f(); return null; } catch (SiteAuthError $e) { return $e->getMessage(); } }

$state = sys_get_temp_dir() . '/siteauth-sites-' . bin2hex(random_bytes(4));
mkdir($state, 0700);
$real = json_decode(file_get_contents(__DIR__ . '/../roles.json'), true);
$all = array_keys($real['privileges']);
/** Boots $domain, with $email signed in and $off switched off. */
$boot = function ($domain, $users, $email = null, $off = [], $file = null) use ($state) {
    $c = ['site_name' => $domain, 'domain' => $domain, 'users' => $users, 'sysadmins' => ['ken@example.org'],
          'state_dir' => "$state/$domain", 'cookies' => [], 'google' => []] + ($file ? ['roles_file' => $file] : []);
    SiteAuth::boot($c);
    if ($email) SiteAuth::boot(['cookies' => ['__Host-siteauth' => SiteAuth::makeSession($email, $off)]] + $c);
};
$listed = function () { return array_column(SiteAuth::heldPrivileges(), 'key'); };

// What each role grants. A change to roles.json's sites must not change this; a change to a role changes it here too.
$grants = ['music' => ['music'], 'emorph' => ['emorph'], 'member' => ['member'], 'editor' => ['site.chat', 'site.preview'],
           'webdev' => ['site.chat', 'site.preview', 'site.publish'], 'multisite' => ['multisite'],
           'sysadmin' => ['music', 'emorph', 'member', 'site.chat', 'site.preview', 'site.publish', 'users.manage', 'multisite']];
check(array_keys($real['roles']) === array_keys($grants), 'every role is in this table');
foreach (array_keys($real['sites']) as $domain) {
    $boot($domain, []);
    $same = true;
    foreach ($grants as $role => $privs) $same = $same && SiteAuth::privilegesOf([$role]) === $privs;
    check($same, "$domain: every role grants what it always did");
    $boot($domain, [], 'ken@example.org');
    check(SiteAuth::user()['privileges'] === $all && SiteAuth::user()['roles'] === ['sysadmin'], "$domain: a sysadmin still holds every privilege");
    check($listed() === SiteAuth::sitePrivileges() && !array_diff(SiteAuth::sitePrivileges(), $real['sites'][$domain]), "$domain: and is listed only the site's own");
}

// The list, site by site.
$boot('agi.green', ['tester@example.org' => 'emorph'], 'ken@example.org');
check($listed() === ['emorph', 'member', 'users.manage'], 'agi.green lists eMorph, member and who holds which role: no music, no web agent');
$boot('centerfortheholylight.org', ['singer@example.org' => 'music'], 'ken@example.org');
check($listed() === ['music', 'site.chat', 'site.preview', 'site.publish'], 'the church site lists music and the web agent: no eMorph, no member');
$boot('seehart.com', [], 'ken@example.org');
check($listed() === ['site.chat', 'site.preview', 'site.publish', 'users.manage'], 'seehart.com lists the web agent, and who holds which role for its admin page');
$boot('agi.green', ['tester@example.org' => 'emorph'], 'tester@example.org');
check($listed() === ['emorph'] && SiteAuth::can('emorph') && !SiteAuth::can('member'), 'a tester sees and holds only theirs');

// A role is given on one site, and only where it belongs.
$boot('centerfortheholylight.org', ['singer@example.org' => 'music'], 'tester@example.org');
check(SiteAuth::user() === null, 'a role on agi.green is none on the church site');
$e = refusal(function () use ($boot) { $boot('agi.green', ['x@example.org' => 'music']); });
check(strpos((string)$e, 'agi.green') !== false && strpos($e, 'music') !== false, 'giving a role on a site it does not belong to is an error that names both');
check(refusal(function () use ($boot) { $boot('centerfortheholylight.org', ['x@example.org' => 'webmaster']); }) === null, 'an alias counts as its role');
$part = testModel($state, ['site.chat']);
check(refusal(function () use ($boot, $part) { $boot('example.org', ['x@example.org' => 'webdev'], null, [], $part); }) !== null, 'so is one with a privilege the site does not list');

// What the mapping leaves out is an error, never hidden or shown on a guess.
$bad = function ($change, $domain = 'example.org') use ($boot, $state) {
    $file = testModel($state, null, $change);
    return (string)refusal(function () use ($boot, $domain, $file) { $boot($domain, [], null, [], $file); });
};
check($bad(function ($m) { return $m; }) === '', 'the test model itself is fine');
$new = function ($m) { $m['privileges']['new.thing'] = 'New'; $m['roles']['newrole'] = ['new.thing']; return $m; };
check(strpos($bad($new), 'new.thing') !== false, 'a privilege on no site is an error');
check(strpos($bad(function ($m) { $m['sites']['example.org'][] = 'typo'; return $m; }), 'typo') !== false, 'so is a site naming an unknown one');
check(strpos($bad(function ($m) { return $m; }, 'other.org'), 'other.org') !== false, 'and a website the mapping does not name');
$boot('agi.green', [], 'ken@example.org');
check(strpos((string)refusal(function () { SiteAuth::can('music'); }), 'music') !== false, 'and a page that asks for a privilege its site does not list');

// Saving a site's list leaves the ones it doesn't show as they were.
$boot('agi.green', [], 'ken@example.org', ['music', 'member']);
SiteAuth::setPrivilegesOff(['emorph']);
check(SiteAuth::user()['off'] === ['music', 'emorph'], 'an unlisted one that was off stays off, a listed one follows the list');
$boot('agi.green', [], 'ken@example.org');
SiteAuth::setPrivilegesOff(['member']);
check(SiteAuth::user()['off'] === ['member'], 'an unlisted one that was on stays on');

// Over HTTP, on the real agi.green list: the page, the form and me.php.
$root = "$state/www";
mkdir("$root/auth", 0700, true);
$x = function ($v) { return var_export($v, true); };
file_put_contents("$root/boot.php", '<?php require_once ' . $x(realpath(__DIR__ . '/../siteauth.php')) . "; SiteAuth::boot(['site_name' => 'T', 'domain' => 'agi.green',"
    . " 'users' => [], 'sysadmins' => ['ken@example.org'], 'state_dir' => " . $x("$state/http") . ", 'cookie_secure' => false]);");
file_put_contents("$root/auth/me.php", '<?php require __DIR__ . "/../boot.php"; SiteAuth::handleMe();');
file_put_contents("$root/auth/index.php", '<?php require __DIR__ . "/../boot.php"; SiteAuth::handleLogin();');
$s = stream_socket_server('tcp://127.0.0.1:0'); $addr = stream_socket_get_name($s, false); fclose($s);
$proc = proc_open([PHP_BINARY, '-S', $addr, '-t', $root], [1 => ['file', "$state/log", 'w'], 2 => ['file', "$state/log", 'w']], $pipes);
for ($i = 0; $i < 100 && !($c = @stream_socket_client("tcp://$addr")); $i++) usleep(50000);
SiteAuth::boot(['site_name' => 'T', 'domain' => 'agi.green', 'users' => [], 'sysadmins' => ['ken@example.org'], 'state_dir' => "$state/http",
                'cookie_secure' => false, 'cookies' => []]);
$jar = ['siteauth' => SiteAuth::makeSession('ken@example.org', ['music'])];
$http = function ($path, $body = null, $headers = []) use ($addr, &$jar) {
    $headers[] = 'Cookie: ' . implode('; ', array_map(function ($k) use ($jar) { return "$k={$jar[$k]}"; }, array_keys($jar)));
    if ($body !== null && !preg_grep('/^Content-Type/', $headers)) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $out = file_get_contents("http://$addr$path", false, stream_context_create(['http' => ['method' => $body === null ? 'GET' : 'POST',
        'header' => $headers, 'content' => (string)$body, 'ignore_errors' => true, 'follow_location' => 0]]));
    foreach ($http_response_header as $h) if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $h, $m)) $jar[$m[1]] = $m[2];
    return $out;
};
$me = json_decode($http('/auth/me.php?held=1'), true);
check($me['site'] === 'agi.green' && $me['here'] === ['emorph', 'member', 'users.manage'] && array_column($me['held'], 'key') === $me['here']
    && count($me['privileges']) === count($all) - 1, 'me.php: this site, its privileges, and all they hold');
$page = $http('/auth/');
check(substr_count($page, 'name="on[]"') === 3 && strpos($page, 'hinarios') === false && strpos($page, "Claude agent") === false
    && strpos($page, 'sysadmin on agi.green') !== false, '/auth/ lists three, and says the role is on agi.green');
$http('/auth/', http_build_query(['csrf' => $me['csrf'], 'next' => '/', 'privileges' => 1, 'on' => ['emorph', 'users.manage'], 'shown' => $me['here']]));
$got = json_decode($http('/auth/me.php'), true);
check($got['off'] === ['music', 'member'], 'saving the page: member off as unticked, the unlisted ones untouched');
$http('/auth/me.php', '{"off":[]}', ['Content-Type: application/json', "X-SiteAuth-CSRF: {$me['csrf']}"]);
$got = json_decode($http('/auth/me.php'), true);
check($got['off'] === ['music'], "the badge's Turn all on: this site's are on, the unlisted ones untouched");

proc_terminate($proc);
exec('rm -rf ' . escapeshellarg($state));
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
