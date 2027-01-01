<?php
// php web/siteagent/tests/site_test.php  (after composer install in web/siteagent; exit 0 = all passed)
// /webdev/ of a site with a test site, over HTTP with the real sign-in: who sees what, the keys, and a change that is published.
// Stand-ins for GitHub, Anthropic and Claude; no network. With `serve` as an argument it stays up, to look at in a browser.
error_reporting(E_ALL);
$shared = dirname(__DIR__, 2);
$bad = 0;
function check($ok, $what) { global $bad; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $bad++; }

$account = sys_get_temp_dir() . '/siteagent-site-' . bin2hex(random_bytes(4));
$root = "$account/stage/example.org/public";
mkdir("$root/auth/lib", 0700, true);
mkdir("$root/webdev/lib", 0700, true);
mkdir("$account/example.org/webdev/lib", 0700, true);
foreach (['siteauth.php', 'roles.json'] as $f) copy("$shared/siteauth/$f", "$root/auth/lib/$f");
copy("$shared/siteauth/badge.js", "$root/auth/badge.js");
foreach (['SiteAgent.php', 'SiteAgentKeys.php', 'SiteAgentPage.php', 'SiteAgentSite.php'] as $f) copy("$shared/siteagent/$f", "$root/webdev/lib/$f");
symlink("$shared/siteagent/vendor", "$root/webdev/lib/vendor");
$roles = json_decode(file_get_contents("$root/auth/lib/roles.json"), true);
$roles['sites'] = ['example.org' => ['site.chat', 'site.preview', 'site.publish', 'users.manage']] + $roles['sites'];
file_put_contents("$root/auth/lib/roles.json", json_encode($roles));
$config = ['site_name' => 'Example', 'domain' => 'example.org', 'sysadmins' => ['terry@example.org', 'ken@example.org'], 'users' => ['friend@example.org' => 'editor'],
           'more_emails' => ['ken@example.org' => ['ken@other.example']], 'cookie_secure' => false];
file_put_contents("$root/auth/config.php", '<?php return ' . var_export($config, true) . ';');
file_put_contents("$root/auth/boot.php", "<?php define('SITEAUTH', 1); require_once __DIR__ . '/lib/siteauth.php'; SiteAuth::boot(require __DIR__ . '/config.php');");
file_put_contents("$root/auth/index.php", "<?php require __DIR__ . '/boot.php'; SiteAuth::handleLogin();");
file_put_contents("$root/auth/me.php", "<?php require __DIR__ . '/boot.php'; SiteAuth::handleMe();");
copy(__DIR__ . '/fakes.php', "$root/webdev/fakes.php");
file_put_contents("$root/webdev/index.php", <<<'PHP'
<?php
require __DIR__ . '/../auth/boot.php';
require __DIR__ . '/lib/SiteAgentSite.php';
require __DIR__ . '/lib/vendor/autoload.php';
require __DIR__ . '/fakes.php';
$fake = dirname(__DIR__, 2) . '/fake';
SiteAgentSite::handle(['repo' => 'owner/repo', 'other_repo' => 'owner/private', 'month_usd' => 20, 'keys_by' => ['ken@example.org'],
    'publish' => ['open' => is_file("$fake-open"), 'why' => 'Publishing opens once Ken has tried it.'],
    'github_api' => "http://127.0.0.1:" . ($_SERVER['SERVER_PORT'] + 1), 'anthropic_api' => "http://127.0.0.1:" . ($_SERVER['SERVER_PORT'] + 1),
    'github' => new FakeGitHub("$fake.json"), 'client' => fakeClaude()]);
PHP
);
// The stand-in for the two services that check a key
file_put_contents("$account/api.php", <<<'PHP'
<?php
$key = $_SERVER['HTTP_X_API_KEY'] ?? null;
if ($key !== null) { http_response_code($key === 'sk-ant-' . str_repeat('good', 8) ? 200 : 401); exit('{}'); }
$token = substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', strlen('Bearer github_pat_'));
$blob = $_SERVER['REQUEST_URI'] === '/repos/owner/repo/git/blobs' && $_SERVER['REQUEST_METHOD'] === 'POST';
if (strpos($token, 'soon') === 0) header('GitHub-Authentication-Token-Expiration: ' . gmdate('Y-m-d H:i:s', time() + 5 * 86400 + 60) . ' UTC');
http_response_code(strpos($token, 'bad') === 0 ? 401 : ($blob ? (strpos($token, 'read') === 0 ? 403 : 201) : (strpos($token, 'wide') === 0 ? 200 : 404)));
echo '{}';
PHP
);
require __DIR__ . '/fakes.php';
$c0 = str_repeat('0', 40);
$repo = new FakeGitHub("$account/stage/example.org/fake.json");
$repo->start(['site/index.html' => '<h1>Hello</h1>', 'site/x.php' => 'old code']);
$built = function ($dir, $commit) { file_put_contents("$dir/webdev/lib/built.json", json_encode(['commit' => $commit])); };
$built($root, $c0);

$port = random_int(20000, 40000);
$run = function ($cmd) use ($account) { return proc_open($cmd, [['file', '/dev/null', 'r'], ['file', "$account/log", 'a'], ['file', "$account/log", 'a']], $pipes, null, ['PATH' => getenv('PATH'), 'PHP_CLI_SERVER_WORKERS' => '4']); };
$servers = [$run([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root]), $run([PHP_BINARY, '-S', '127.0.0.1:' . ($port + 1), "$account/api.php"])];
register_shutdown_function(function () use ($servers, $account) { foreach ($servers as $p) proc_terminate($p); exec('rm -rf ' . escapeshellarg($account)); });
for ($i = 0; $i < 50 && !(@fsockopen('127.0.0.1', $port) && @fsockopen('127.0.0.1', $port + 1)); $i++) usleep(100000);

define('SITEAUTH', 1);
require "$root/auth/lib/siteauth.php";
SiteAuth::boot(['state_dir' => "$account/stage/example.org/.siteauth/example.org", 'cookies' => []] + $config);
$session = function ($who) { return 'siteauth=' . SiteAuth::makeSession($who); };
$ask = function ($who, $path, $post = null, $host = 'stage.example.org', array $more = []) use ($port, $session, &$head) {
    $h = ["Host: $host"];
    $csrf = str_repeat('ab', 16);
    $cookie = ($who ? $session($who) . '; ' : '') . "siteauth-csrf=$csrf";
    $http = ['follow_location' => 0, 'ignore_errors' => true, 'timeout' => 30];
    if (is_array($post)) {
        $json = strpos($path, 'api=') !== false;
        $h[] = 'Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded');
        if ($json) $h[] = 'X-SiteAgent: 1';
        $http += ['method' => 'POST', 'content' => $json ? json_encode($post) : http_build_query($post + ['csrf' => $csrf])];
    }
    $http['header'] = array_merge($h, ["Cookie: $cookie"], $more);
    $body = (string)file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => $http]));
    $head = implode("\n", $http_response_header);
    return $body;
};
$api = function ($who, $call, $post = null) use ($ask) { return json_decode($ask($who, "/webdev/?api=$call", $post), true); };
$ken = 'ken@other.example';         // his second address, same account
$terry = 'terry@example.org';

// ---- Who gets in, and who sees the keys
$ask(null, '/webdev/');
check(strpos($head, ' 302 ') && strpos($head, '/auth/?next=') !== false, 'signed out: to the sign-in');
$ask('friend@example.org', '/webdev/');
check(strpos($head, ' 403 ') !== false, 'an editor may not publish, so not in');
$body = $ask($terry, '/webdev/');
check(strpos($body, 'Change the website') !== false && strpos($body, 'Settings') === false && strpos($body, 'name="key"') === false, 'Terry gets the agent, and no way to the keys');
check($api($terry, 'state')['ready'] === false && strpos($ask($terry, '/webdev/?setup'), 'name="key"') === false, 'which is not set up yet; the keys page is not theirs');
$body = $ask($terry, '/webdev/?setup', ['do' => 'anthropic', 'key' => 'sk-ant-' . str_repeat('good', 8)]);
check(!is_file("$account/.siteauth/siteagent/anthropic.json"), 'nor can they set one');
$body = $ask($ken, '/webdev/');
check(strpos($body, 'needs two keys') !== false && substr_count($body, 'type="password"') === 2, 'Ken is asked for the two keys, whichever address he uses');
check(strpos($body, 'contents=write') !== false && strpos($body, 'expires_in=none') !== false && strpos($body, '<b>repo</b>') !== false, 'with a link that fills GitHub\'s form in');

// ---- The keys
$type = function ($do, $key) use ($ask, $ken) { preg_match('#<p class="msg" role="status"><b>(.*?)</b>#', $ask($ken, '/webdev/?setup', ['do' => $do, 'key' => $key]), $m); return html_entity_decode($m[1] ?? '', ENT_QUOTES); };
check(strpos($type('anthropic', 'hello'), 'not an Anthropic API key') !== false, 'not a key');
check(strpos($type('anthropic', 'sk-ant-' . str_repeat('nope', 8)), 'refused') !== false, 'a key that Anthropic refuses');
check(strpos($type('anthropic', ' sk-ant-' . str_repeat('good', 8) . "\n"), 'It works') === 0, 'a good one is kept');
foreach (['ghp_' . str_repeat('a', 30) => 'classic', 'x' => 'not a GitHub token', 'github_pat_bad' . str_repeat('a', 30) => 'refused', 'github_pat_read' . str_repeat('a', 30) => "can't change files",
          'github_pat_wide' . str_repeat('a', 30) => 'other repositories'] as $t => $why) check(strpos($type('github', $t), $why) !== false, "a token is refused: $why");
check(strpos($type('github', 'github_pat_soon' . str_repeat('a', 30)), 'It works') === 0 && strpos($ask($ken, '/webdev/'), 'stops working in 5 days') !== false, 'one that ends soon is kept, with a warning');
check(strpos($type('github', 'github_pat_good' . str_repeat('a', 30)), 'It works') === 0 && strpos($ask($ken, '/webdev/'), 'stops working') === false, 'a good one');
$files = ["$account/.siteauth/siteagent/anthropic.json", "$account/stage/example.org/.siteauth/example.org/webdev/github.json"];
check(array_map(function ($f) { return fileperms($f) & 0777; }, $files) === [0600, 0600], 'both outside the web root, for the account alone');
$body = $ask($ken, '/webdev/?setup') . $ask($ken, '/webdev/');
check(strpos($body, 'goodgood') === false && strpos($body, 'github_pat_good') === false && strpos($body, '$0.00 of $20') !== false, 'and no page shows one again; the month\'s limit is there');
$body = $ask($ken, '/webdev/?setup', ['do' => 'forget-github', 'csrf' => 'x']);
check(strpos($head, ' 403 ') !== false && is_file($files[1]), 'a form from elsewhere changes nothing');

// ---- A change, and publishing it
$turn = function ($who, $text) use ($api) { $v = $api($who, 'send', ['text' => $text]); for ($i = 0; $i < 9 && empty($v['done']); $i++) $v = $api($who, 'step', []); return $v; };
$v = $turn($terry, 'Say Welcome');
check(strpos(end($v['log'])['text'], 'Changed /index.html for the test site') === 0, 'Terry asks for a change, and it is made');
$c = $api($terry, 'changes');
check($c['changes'][0]['live'] === null && strpos($c['waiting']['blocked'], "example.org doesn't say") === 0, 'a live site without the agent: nothing can be published');
$built("$account/example.org", $c0);
$built($root, $repo->head());
$c = $api($terry, 'changes');
check($c['changes'][0]['live'] !== null && array_keys($c['waiting']['files']) === ['index.html'] && $c['waiting']['blocked'] === null, 'it is on the test site, and waits');
$r = $api($terry, 'release', ['stage' => $c['waiting']['stage']]);
check($r['error'] === 'Publishing opens once Ken has tried it.' && $repo->tags() === [], 'closed: not even by asking the server directly');
touch("$account/stage/example.org/fake-open");
$r = $api($terry, 'release', ['stage' => $c['waiting']['stage']]);
$tags = $repo->tags();
check(strpos(end($r['log'])['text'] ?? '', 'Sent to example.org') === 0 && count($tags) === 1 && preg_match('#^refs/tags/deploy-\d{8}-\d{4}$#', key($tags)), 'open: one deploy tag');
$built("$account/example.org", current($tags));
$c = $api($ken, 'changes');
check($c['waiting']['files'] === [] && $c['waiting']['changes'] === [] && count($c['changes']) === 1, 'and once it is live, nothing waits, for Ken either');
$turn($terry, 'Say Hello again');
$built($root, $repo->head());

// ---- The live site's own /webdev/
unlink("$root/webdev/lib/built.json");
$account2 = "$account/example.org";
exec('cp -r ' . escapeshellarg("$root/auth") . ' ' . escapeshellarg($account2) . ' && cp ' . escapeshellarg("$root/webdev/index.php") . ' ' . escapeshellarg("$root/webdev/fakes.php") . ' ' . escapeshellarg("$account2/webdev/") . " && cp -P $root/webdev/lib/*.php " . escapeshellarg("$account2/webdev/lib/"));
file_put_contents("$account2/webdev/index.php", str_replace("require __DIR__ . '/lib/vendor/autoload.php';\nrequire __DIR__ . '/fakes.php';", "function fakeClaude() {} class FakeGitHub {}", file_get_contents("$account2/webdev/index.php")));
$servers[] = $live = $run([PHP_BINARY, '-S', '127.0.0.1:' . ($port + 2), '-t', $account2]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port + 2); $i++) usleep(100000);
file_get_contents('http://127.0.0.1:' . ($port + 2) . '/webdev/', false, stream_context_create(['http' => ['follow_location' => 0, 'header' => 'Host: example.org']]));
check(in_array('Location: https://stage.example.org/webdev/', $http_response_header, true), 'on the live site it leads to the test site, without the packages');
proc_terminate($live);
$built($root, $repo->head());

if (preg_match('/PHP (?:Warning|Notice|Deprecated|Fatal).*/', (string)file_get_contents("$account/log"), $m)) check(false, "no PHP warnings: $m[0]");
if (($argv[1] ?? '') === 'serve') { echo "http://stage.example.org:$port/webdev/ " . $session($argv[2] ?? $terry) . "\n"; fflush(STDOUT); sleep((int)($argv[3] ?? 60)); }
echo $bad ? "\n$bad failed\n" : "\nall passed\n";
exit($bad ? 1 : 0);
