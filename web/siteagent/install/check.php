<?php
// php check.php SITE: the site's own sign-in and webdev/ on PHP's server, as its test site (install.sh runs it; exit 0 = all passed).
// A config that stops either stops the deploy here. Nothing leaves this machine, and no key is there.
$site = realpath($argv[1]);
define('SITEAUTH', 1);
require "$site/auth/lib/siteauth.php";
$config = require "$site/auth/config.php";
$domain = $config['domain'];
$account = sys_get_temp_dir() . '/webdev-check-' . bin2hex(random_bytes(4));
$home = "$account/stage/$domain";
mkdir($home, 0700, true);
exec('cp -RL ' . escapeshellarg($site) . ' ' . escapeshellarg("$home/public"), $out, $status);       // not a link: PHP would follow it home
if ($status !== 0) exit("FAIL could not copy the site\n");
$bad = 0;
$check = function ($ok, $what) use (&$bad) { echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $bad++; };
$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$home/public"], [['file', '/dev/null', 'r'], ['file', "$account/log", 'a'], ['file', "$account/log", 'a']], $pipes);
register_shutdown_function(function () use ($server, $account) { proc_terminate($server); exec('rm -rf ' . escapeshellarg($account)); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$get = function ($path, $cookie = '') use ($port, $domain, &$status, &$to) {
    $body = (string)file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true, 'timeout' => 30, 'header' => ["Host: stage.$domain", "Cookie: $cookie"]]]));
    $status = (int)explode(' ', $http_response_header[0])[1];
    $to = implode("\n", preg_grep('/^Location:/i', $http_response_header));
    return $body;
};

$people = array_merge($config['sysadmins'], array_keys($config['users']), ...array_values($config['more_emails'] ?? []));
$get('/webdev/');
$check($status === 302 && strpos($to, '/auth/?next=') !== false, 'signed out, /webdev/ sends you to the sign-in');
$body = $get('/auth/');
$check($status === 200 && strpos($body, 'Send me a code') !== false && str_replace($people, '', $body) === $body, 'which opens, and names nobody');
// Multi-site login is for a real server: off here, so that the sessions below are the site's own.
SiteAuth::boot(['state_dir' => "$home/.siteauth/$domain", 'cookies' => [], 'google' => [], 'central' => null] + $config);
$keys = 0;
foreach ($config['sysadmins'] as $i => $main) {
    $seen = [];
    foreach (array_merge([$main], $config['more_emails'][$main] ?? []) as $address) {
        $body = $get('/webdev/?setup', '__Host-siteauth=' . SiteAuth::makeSession($address));
        $seen[] = $status !== 200 ? "HTTP $status" : (strpos($body, 'name="key"') !== false ? 'keys' : (strpos($body, 'Change the website') !== false ? 'agent' : 'something else'));
    }
    $keys += $seen[0] === 'keys' ? 1 : 0;
    $check(count(array_unique($seen)) === 1 && in_array($seen[0], ['keys', 'agent'], true), 'admin ' . ($i + 1) . ', with ' . count($seen) . ' address(es): ' . implode(', ', array_unique($seen)));
}
$check($keys === 1, 'one of them, and no one else, may enter the keys');
if (preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal|Parse).*/', (string)file_get_contents("$account/log"), $m)) $check(false, "no PHP warnings: $m[0]");
exit($bad ? 1 : 0);
