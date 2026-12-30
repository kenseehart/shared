<?php
// php web/siteauth/tests/renew_test.php  (exit code 0 = all passed)
// session_renew: a visit starts the session's days again (me.php), and what must not be renewed isn't.
ob_start();         // me.php sends headers, after this test has printed
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) {
    global $failures;
    echo ($cond ? "ok   " : "FAIL ") . $what . "\n";
    if (!$cond) $failures++;
}

$state = sys_get_temp_dir() . '/siteauth-renew-' . bin2hex(random_bytes(4));
mkdir($state, 0700);
$day = 86400;
$clock = 1000000;
$config = [
    'site_name' => 'Test Site', 'domain' => 'example.org',
    'users' => ['singer@example.org' => 'music', 'dev@example.org' => ['webdev', 'music']],
    'more_emails' => ['singer@example.org' => ['singer@home.example']],
    'state_dir' => "$state/lib", 'roles_file' => testModel($state),
    'now' => function () use (&$clock) { return $clock; },
];
$long = ['session_days' => 400, 'session_renew' => true] + $config;
$cfg = new ReflectionProperty('SiteAuth', 'cfg');
$cfg->setAccessible(true);
/** A request for me.php with the cookie $token: [who it says, the cookie the browser has afterwards]. */
$visit = function ($cfgOf, $token, $method = 'GET') use ($cfg) {
    $_SERVER['REQUEST_METHOD'] = $method;
    SiteAuth::boot(['cookies' => ['__Host-siteauth' => $token]] + $cfgOf);
    ob_start();
    SiteAuth::handleMe();
    return [json_decode(ob_get_clean(), true), $cfg->getValue()['cookies']['__Host-siteauth']];
};
$session = function ($cfgOf, $email, $off = []) { SiteAuth::boot(['cookies' => []] + $cfgOf); return SiteAuth::makeSession($email, $off); };

// The default: 30 days from signing in, whatever the visits.
$t = $session($config, 'dev@example.org');
$clock += 20 * $day;
[$who, $after] = $visit($config, $t);
check($who['email'] === 'dev@example.org' && $after === $t, 'without session_renew a visit changes nothing');

// Someone signed in before a site had it gets the long life at the next visit, with no new code.
[$who, $t] = $visit($long, $t);
check($who['email'] === 'dev@example.org' && $t !== $after, 'a 30-day session is renewed at the first visit');
for ($i = 0; $i < 5; $i++) {
    $clock += 390 * $day;
    [$who, $t] = $visit($long, $t);
}
check($who['email'] === 'dev@example.org', 'with a visit now and then it never ends');
[$who, $same] = $visit($long, $t);
$clock += $day / 2;
[$who, $later] = $visit($long, $t);
check($same === $t && $later === $t, 'renewed at most once a day');
$clock += $day;
check($visit($long, $t)[1] !== $t, 'and again the day after');
$clock += 400 * $day;
[$who, $after] = $visit($long, $t);
check($who === null && $after === $t, 'after 400 days away it is over, and is not renewed');

// It stays the same session otherwise.
$t = $session($config, 'dev@example.org', ['site.publish']);
[$who, $t] = $visit($long, $t);
check($who['off'] === ['site.publish'] && !in_array('site.publish', $who['privileges'], true), 'what is switched off stays off in the reply');
[$who] = $visit($config, $t);
check($who['off'] === ['site.publish'], 'and in the renewed session');
[$who, $t] = $visit($long, $session($config, 'singer@home.example'));
check($who['email'] === 'singer@example.org' && $who['signed_in_with'] === 'singer@home.example', 'it stays the address that signed in');

// Nobody gets in, or stays in, by it.
$gone = ['users' => ['dev@example.org' => 'music'], 'more_emails' => []] + $long;
[$who, $after] = $visit($gone, $t);
check($who === null && $after === $t, 'someone taken off the list is out at once, and is not renewed');
$t = $session($config, 'dev@example.org');
foreach (['' => 'no session', $t . 'x' => 'a changed one'] as $bad => $what) check($visit($long, $bad) === [null, $bad], "$what is not renewed");
[$who, $after] = $visit($long, $t, 'POST');
check(isset($who['error']) && $after === $t, 'a POST that is refused renews nothing');

exec('rm -rf ' . escapeshellarg($state));
echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);
