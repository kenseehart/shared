<?php
// php tests/multisite_test.php   (exit code 0 = all passed)
// Multi-site login between two made-up sites and their central page, each on a php -S of its own, with browsers
// that follow redirects and keep cookies per host. Ken has the privilege; a singer doesn't.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';
require __DIR__ . '/authenticator.php';

$tmp = sys_get_temp_dir() . '/siteauth-multi-' . bin2hex(random_bytes(4));
$bad = 0;
function check($ok, $what) { global $bad; echo ($ok ? 'ok   ' : 'FAIL ') . "$what\n"; if (!$ok) $bad++; }

$model = testModel($tmp, [], function ($m) {
    foreach (['one.example' => ['music', 'site.publish', 'users.manage'], 'two.example' => ['users.manage'], 'id.example' => ['multisite']] as $d => $p) $m['sites'][$d] = $p;
    return $m;
});
$port = [];
foreach (['one.example', 'two.example', 'id.example'] as $i => $d) $port[$d] = random_int(20000, 29000) + $i * 10000;
$sites = [
    'one.example' => ['site_name' => 'One', 'users' => ['singer@example.org' => 'music', 'jeff@example.org' => 'music'], 'central' => ['domain' => 'id.example', 'on' => ['stage'], 'accept' => 'everyone']],
    'two.example' => ['site_name' => 'Two', 'users' => [], 'central' => ['domain' => 'id.example', 'on' => ['stage'], 'accept' => 'admins']],
    'id.example' => ['site_name' => 'Sign-in', 'users' => ['jeff@example.org' => 'multisite'], 'central_of' => ['one.example' => 'One', 'two.example' => 'Two'], 'session_days' => 400, 'session_renew' => true],
];
$lib = var_export(realpath(__DIR__ . '/..') . '/siteauth.php', true);
$boot = '<?php define("SITEAUTH", 1); require_once ' . $lib . '; SiteAuth::boot(require __DIR__ . "/config.php");';
$servers = [];
$serve = function ($d, $root = null) use ($tmp, &$servers, $port) {
    $servers[$d] = proc_open([PHP_BINARY, '-d', "error_log=$tmp/log", '-S', "127.0.0.1:{$port[$d]}", '-t', $root ?: "$tmp/stage/$d/public"],
        [['file', '/dev/null', 'r'], ['file', "$tmp/out", 'a'], ['file', "$tmp/out", 'a']], $pipes);
    for ($i = 0; $i < 100 && !@stream_socket_client("tcp://127.0.0.1:{$port[$d]}"); $i++) usleep(50000);
};
$stop = function ($d) use (&$servers) { proc_terminate($servers[$d]); proc_close($servers[$d]); unset($servers[$d]); };
$configure = function ($d, array $c) use ($tmp, $port, $model) {
    $c += ['domain' => $d, 'sysadmins' => ['ken@example.org'], 'more_emails' => ['ken@example.org' => ['ken@home.example']], 'roles_file' => $model, 'google' => [], 'cookie_secure' => false];
    file_put_contents("$tmp/stage/$d/public/auth/config.php", '<?php return ' . var_export($c, true) . ' + [
        "now" => function () { return time() + (int)file_get_contents(' . var_export("$tmp/clock", true) . '); },
        "mailer" => function ($to, $subject) { file_put_contents(' . var_export("$tmp/mail", true) . ', "$to $subject"); return true; },
        "http_get" => function ($url) {
            $u = parse_url($url);
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RESOLVE => ["{$u["host"]}:{$u["port"]}:127.0.0.1"], CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => ""]);
            return curl_exec($ch) ?: null;
        },
        "site_url" => function ($host) { return "http://$host:" . ' . var_export($port, true) . '[preg_replace("/^stage\\\\./", "", $host)]; }];');
};
file_put_contents("$tmp/clock", '0');
foreach ($sites as $d => $c) {
    mkdir("$tmp/stage/$d/public/auth", 0700, true);
    $configure($d, $c);
    file_put_contents("$tmp/stage/$d/public/auth/boot.php", $boot);
    foreach (['index' => 'handleLogin', 'logout' => 'handleLogout', 'me' => 'handleMe', 'passkey' => 'handlePasskey', 'central' => 'handleCentral'] as $f => $do) {
        file_put_contents("$tmp/stage/$d/public/auth/$f.php", "<?php require __DIR__ . '/boot.php'; SiteAuth::$do();");
    }
    $page = function ($p) { return "<?php require __DIR__ . '/auth/boot.php'; \$u = SiteAuth::requirePrivilege('$p'); echo 'PAGE for ' . \$u['email'] . ' off ' . implode(',', \$u['off']);"; };
    file_put_contents("$tmp/stage/$d/public/admin.php", $page('users.manage'));
    file_put_contents("$tmp/stage/$d/public/music.php", $page('music'));
    file_put_contents("$tmp/stage/$d/public/who.php", "<?php require __DIR__ . '/auth/boot.php'; \$u = SiteAuth::user(); echo \$u ? 'IN ' . \$u['email'] . (SiteAuth::can('users.manage') ? ' admin' : '') : 'OUT';");
    file_put_contents("$tmp/stage/$d/public/index.php", $d === 'id.example' ? "<?php require __DIR__ . '/auth/boot.php'; SiteAuthCentral::home();" : '<?php echo "front page";');
    $serve($d);
}
register_shutdown_function(function () use (&$servers, $tmp) { foreach ($servers as $p) proc_terminate($p); exec('rm -rf ' . escapeshellarg($tmp)); });
$later = function ($seconds) use ($tmp) { file_put_contents("$tmp/clock", (string)((int)file_get_contents("$tmp/clock") + $seconds)); };

final class Browser
{
    public $jar = [], $trail = [], $status, $body, $url, $headers, $port;
    function __construct($port) { $this->port = $port; }
    private static function base($d) { return strpos($d, 'stage.') === 0 ? substr($d, 6) : $d; }
    function at($d, $path) { return "http://$d:{$this->port[self::base($d)]}$path"; }
    /** Opens an address as a browser does, and says where it ended up: "host /path". */
    function open($url, $post = null, array $headers = [], $follow = true)
    {
        $this->trail = [];
        for ($n = 0; $n < 12; $n++) {
            $u = parse_url($url);
            $this->trail[] = $u['host'] . ' ' . $u['path'];
            $cookies = [];
            foreach ($this->jar[$u['host']] ?? [] as $k => $v) $cookies[] = "$k=$v";
            $ch = curl_init($url);
            $got = [];
            curl_setopt_array($ch, [CURLOPT_RESOLVE => ["{$u['host']}:{$u['port']}:127.0.0.1"], CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => implode('; ', $cookies), CURLOPT_HTTPHEADER => $headers, CURLOPT_PROXY => '',
                CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$got) { $got[] = trim($l); return strlen($l); }] + ($post !== null ? [CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post] : []));
            $this->body = (string)curl_exec($ch);
            $this->status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $this->headers = implode("\n", $got);
            $this->url = $url;
            $to = null;
            foreach ($got as $l) {
                if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $l, $m)) { if ($m[2] === '' || $m[2] === 'deleted') unset($this->jar[$u['host']][$m[1]]); else $this->jar[$u['host']][$m[1]] = $m[2]; }
                if (preg_match('/^Location: (.*)$/i', $l, $m)) $to = $m[1];
            }
            if ($to === null || !$follow) return $u['host'] . ' ' . $u['path'];
            $url = preg_match('~^http~', $to) ? $to : "http://{$u['host']}:{$u['port']}" . ($to[0] === '/' ? $to : preg_replace('~[^/]*$~', '', $u['path']) . $to);
            $post = null;
        }
        throw new Exception('goes round in circles: ' . implode(', ', $this->trail));
    }
    function go($d, $path) { return $this->open($this->at($d, $path)); }
    function says($text) { return strpos(html_entity_decode($this->body, ENT_QUOTES), $text) !== false; }
    function field($name) { return preg_match('/name="' . $name . '" value="([^"]*)"/', $this->body, $m) ? html_entity_decode($m[1]) : null; }
    /** Signs in with a code on the sign-in page that is open. */
    function code($email)
    {
        global $tmp, $later;
        $later(61);
        $page = $this->url;
        $form = ['csrf' => $this->field('csrf'), 'next' => $this->field('next'), 'email' => $email];
        $this->open($page, $form);
        preg_match('/(\d{6})/', file_get_contents("$tmp/mail"), $m);
        return $this->open($page, $form + ['code' => $m[1]]);
    }
    private function passkeyCall($d, array $body)
    {
        $this->open($this->at($d, '/auth/passkey.php'), json_encode($body), ['Content-Type: application/json', 'X-SiteAuth-CSRF: ' . $this->jar[$d]['siteauth-csrf']]);
        return json_decode($this->body, true);
    }
    function addPasskey($d, $key)
    {
        $o = $this->passkeyCall($d, ['op' => 'register-options']);
        return $this->passkeyCall($d, ['op' => 'register', 'credential' => $key->create($o['challenge'], $d, "https://$d")]);
    }
    /** Uses a passkey on the page that is open, as its script does. */
    function passkey($key)
    {
        $d = parse_url($this->url, PHP_URL_HOST);
        preg_match('/SA_NEXT=("(?:[^"\\\\]|\\\\.)*")/', $this->body, $m);
        $o = $this->passkeyCall($d, ['op' => 'login-options']);
        $r = $this->passkeyCall($d, ['op' => 'login', 'next' => json_decode($m[1]), 'credential' => $key->get($o['challenge'], "https://$d", 1, $d)]);
        return $this->open($r['next'][0] === '/' ? $this->at($d, $r['next']) : (preg_match('~^http~', $r['next']) ? $r['next'] : $this->at($d, '/auth/' . $r['next'])));
    }
    function saw($d) { return (bool)preg_grep('/^' . preg_quote($d) . ' /', $this->trail); }
}
$one = 'stage.one.example'; $two = 'stage.two.example'; $id = 'stage.id.example';
$new = function () use ($port) { return new Browser($port); };
$who = function ($b, $d) { $b->go($d, '/who.php'); return $b->body; };

// Someone without the privilege.
$s = $new();
$s->go($one, '/music.php');
check(!$s->saw($id) && $s->says('Send me a code') && stripos($s->body, 'multi') === false, 'a singer gets the site\'s own sign-in page, with no word of this');
$s->code('singer@example.org');
check(!$s->saw($id) && $s->body === 'PAGE for singer@example.org off ', 'and signs in without passing the central page');

// Ken, before any of it: as ever.
$k = $new();
$k->go($one, '/admin.php');
$k->code('ken@example.org');
check(!$k->saw($id) && $k->body === 'PAGE for ken@example.org off ', 'before he links it, Ken signs in and opens the admin page as ever');

// The central page, and the first time on each site.
check($k->go($id, '/') === "$id /auth/", 'the central page asks for a sign-in');
$k->code('ken@home.example');
check($k->says('Your sites') && $k->says('Two'), 'and lists his sites');
$key = new Authenticator(-7);
$r = $k->addPasskey($id, $key);
check(!empty($r['id']), 'he adds a passkey there');
check($k->go($one, '/auth/central.php') === "$one /auth/" && $k->says('links this site') && $who($k, $one) === 'OUT', 'the first time, the site asks him to sign in once more');
$k->go($one, '/auth/?central=link&next=%2F');
check($k->code('ken@home.example') === "$one /" && $k->saw($id), 'he does, and passes the central page on the way in');
check($who($k, $one) === 'IN ken@example.org', 'signed in, and the admin pages wait for the passkey');
$k->go($two, '/auth/central.php');
$k->code('ken@example.org');
check($who($k, $two) === 'IN ken@example.org', 'the second site is linked the same way');

// A new browser: signing in on one site counts for the other.
$b = $new();
$b->go($one, '/music.php');
$b->code('ken@example.org');
check($b->saw($id) && $b->body === 'PAGE for ken@example.org off ', 'in a new browser he signs in on one site');
check($b->go($two, '/auth/central.php?next=/who.php') === "$two /who.php" && $b->body === 'IN ken@example.org', 'and is in at the other with no code');
unset($b->jar[$two]['siteauth']);                       // its days are over
check($who($b, $two) === 'OUT', 'when a site\'s own sign-in is over');
$b->open($b->at($two, '/auth/me.php'));
check(strpos($b->headers, 'X-SiteAuth-Come-Back: 1') !== false && $b->body === 'null', 'the badge is told that it can come back');
$b->open($b->at($two, '/admin.php'), null, ['Sec-Fetch-Mode: cors'], false);
check(strpos($b->headers, '/auth/?next=') !== false, 'a script\'s request is not sent on a trip');

// Admin pages.
$b->go($two, '/admin.php');
check(parse_url($b->url, PHP_URL_HOST) === $id && $b->says('Use my passkey'), 'an admin page asks for the passkey, on the central page');
$stolen = clone $b;                                     // a copy of this browser, taken now
check($stolen->go($one, '/music.php') === "$one /music.php" && $stolen->status === 200, 'a copy of his sign-ins works');
check($b->passkey($key) === "$two /admin.php" && $b->body === 'PAGE for ken@example.org off ', 'with the passkey it opens');
check($b->go($one, '/admin.php') === "$one /admin.php" && $b->body === 'PAGE for ken@example.org off ' && $b->saw($id), 'and so do the other site\'s, without asking again');
check($who($b, $one) === 'IN ken@example.org admin', 'can() says so too');
check($who($stolen, $one) === 'OUT' && $who($stolen, $two) === 'OUT', 'the copy has stopped working on both sites');
$stolen->go($two, '/admin.php');
check(!$stolen->says('PAGE'), 'and opens nothing by going round by the central page');
check($who($k, $one) === 'IN ken@example.org', 'his first browser goes on');
$later(86401);
check($who($b, $one) === 'IN ken@example.org', 'a day later the admin pages wait again');
$b->go($one, '/admin.php');
check($b->says('Use my passkey'), 'and ask for the passkey');
$b->passkey($key);
check($b->body === 'PAGE for ken@example.org off ', 'which opens them for another day');

// Switched-off privileges stay off when the sign-in comes round again.
$b->go($one, '/auth/');
preg_match('/<input type="hidden" name="privileges".*?<\/form>/s', $b->body, $m);
preg_match_all('/name="shown\[\]" value="([^"]+)"/', $m[0], $shown);
preg_match_all('/name="on\[\]" value="([^"]+)" checked/', $m[0], $on);
check($on[1] === $shown[1], 'the checkboxes show what he holds as on');
$b->open($b->at($one, '/auth/'), ['csrf' => $b->field('csrf'), 'next' => '/music.php', 'privileges' => 1, 'shown' => $shown[1], 'on' => ['music', 'users.manage']]);
check($b->body === 'PAGE for ken@example.org off site.publish', 'he switches one off');
$b->go($one, '/auth/central.php?next=/music.php');
check($b->body === 'PAGE for ken@example.org off site.publish', 'and it stays off after another trip');

// An answer is for one site, one browser, once.
$b->open($b->at($one, '/auth/central.php?next=/music.php'), null, [], false);
preg_match('/^Location: (.*)$/mi', $b->headers, $m);
$b->open(trim($m[1]), null, [], false);
preg_match('/^Location: (.*)$/mi', $b->headers, $m);
$answer = trim($m[1]);
$x = $new();
$x->open($answer);
check($who($x, $one) === 'OUT', 'an answer opened in another browser signs nobody in');
$b->go($one, '/auth/logout.php');
$b->open($answer);
check($who($b, $one) === 'OUT', 'nor does one that was used before');
$b->open($b->at($one, '/auth/central.php?next=/music.php'), null, [], false);
preg_match('/^Location: (.*)$/mi', $b->headers, $m);
$b->open(trim($m[1]), null, [], false);
preg_match('/^Location: (.*)$/mi', $b->headers, $m);
$answer = trim($m[1]);
$b->open(str_replace($b->at($one, ''), $b->at($two, ''), $answer));
check(strpos(urldecode($b->url), 'late') !== false || parse_url($b->url, PHP_URL_PATH) === '/', 'the other site refuses it');
$later(61);
$b->open($answer);
check($who($b, $one) === 'OUT', 'and a minute later it is too late');
list($p) = explode('.', substr($answer, strpos($answer, '?a=') + 3));
$data = json_decode(unb64u($p), true);
check(!array_filter($data, function ($v) { return is_string($v) && strpos($v, '@') !== false; }) && strpos(json_encode($data), 'two') === false, 'an answer holds no address and no other site');

// Signing out.
$b->go($two, '/auth/central.php?next=/');
$copy = clone $b;
$b->go($two, '/auth/logout.php');
check($who($copy, $two) === 'OUT', 'signing out of a site ends that sign-in, in a copy too');
check($b->go($two, '/admin.php') === "$two /auth/" && !$b->saw($id), 'and the site doesn\'t sign him in again by itself');
$k->go($one, '/auth/central.php?next=/'); $k->go($two, '/auth/central.php?next=/'); $b->go($one, '/auth/central.php?next=/');
check(substr_count($who($k, $one) . $who($k, $two) . $who($b, $one), 'IN ken@example.org') === 3, 'two browsers, signed in');
$later(2);
$k->go($id, '/');
$k->open($k->at($id, '/'), ['csrf' => $k->field('csrf'), 'everywhere' => 1]);
check($k->says('Signed out everywhere') && $who($k, $one) . $who($k, $two) . $who($b, $one) === 'OUTOUTOUT', '"Sign out everywhere" ends them all');
check($b->go($one, '/music.php') === "$one /auth/", 'and the central page knows neither browser');
check($who($s, $one) === 'IN singer@example.org', 'the singer is still signed in');
$later(2);
$b->code('ken@example.org');
check($b->body === 'PAGE for ken@example.org off ' && $b->saw($id), 'he signs in again with a code as usual');
check($b->go($two, '/auth/central.php?next=/who.php') === "$two /who.php" && $b->body === 'IN ken@example.org', 'which counts for the other site again');

// Whom a site accepts: two.example takes only its admins.
$j = $new();
$j->go($id, '/'); $j->code('jeff@example.org');
$configure('two.example', ['users' => ['jeff@example.org' => 'sysadmin'], 'sysadmins' => ['ken@example.org']] + $sites['two.example']);
$j->go($two, '/auth/central.php'); $j->code('jeff@example.org');
check($who($j, $two) === 'IN jeff@example.org', 'another person with the privilege, an admin there');
check($who($b, $two) === 'IN ken@example.org', 'is another person there than Ken');
$configure('two.example', ['users' => ['jeff@example.org' => 'emorph'], 'roles_file' => testModel($tmp, [], function ($m) { foreach (['one.example', 'two.example', 'id.example'] as $d) $m['sites'][$d] = array_keys($m['privileges']); return $m; })] + $sites['two.example']);
check($who($j, $two) === 'OUT', 'no longer an admin there: what the central page opened for him is over');
check($j->go($two, '/auth/central.php?quiet=1&next=/who.php') === "$two /who.php" && $j->body === 'OUT', 'a page that asks for no sign-in just opens');
$j->go($two, '/auth/central.php');
check($j->says("doesn't take"), 'and the site says that it doesn\'t take it');
$j->code('jeff@example.org');
check($who($j, $two) === 'IN jeff@example.org' && !$j->saw($id), 'he signs in there as usual');
$configure('two.example', $sites['two.example']);

// The live copy of a site takes no part. Its folder is ~/<domain>, not ~/stage/<domain>/public.
$stop('one.example');
exec('mkdir ' . escapeshellarg("$tmp/home") . ' && cp -r ' . escapeshellarg("$tmp/stage/one.example/public") . ' ' . escapeshellarg("$tmp/home/one.example"));
$serve('one.example', "$tmp/home/one.example");
$l = $new();
$l->open($l->at('one.example', '/auth/central.php'));
check($l->status === 404 && !$l->saw('id.example'), 'on a tier where it is off, there is nothing at that address');
$l->go('one.example', '/admin.php');
$l->code('ken@example.org');
check($l->body === 'PAGE for ken@example.org off ', 'and signing in and admin pages are as ever');
check(!is_dir("$tmp/home/.siteauth/one.example/multisite"), 'and it makes no keys');
$stop('one.example');
$serve('one.example');

// Any other name for stage's folder is stage too, so none of them opens an admin page without the passkey.
$later(86401);
foreach (["stage.one.example.", "stage.one.example.:{$port['one.example']}", 'stage.one.example:', 'one.example', 'x'] as $name) {
    $b->open($b->at($one, '/who.php'), null, ["Host: $name"]);
    check($b->body === 'IN ken@example.org', "asked for as \"$name\", the admin pages still wait");
}

// Nobody takes another's place: a pending link used with another account changes nothing.
file_put_contents("$tmp/links", file_get_contents("$tmp/stage/one.example/.siteauth/one.example/multisite/links.json"));
$links = "$tmp/stage/one.example/.siteauth/one.example/multisite/links.json";
file_put_contents($links, '{}');
$b->go($one, '/auth/central.php');
$b->code('singer@example.org');
check(json_decode(file_get_contents($links), true) !== [] && $who($b, $one) === 'IN singer@example.org', 'whoever signs in first is linked');
$k->go($id, '/'); $k->code('ken@example.org');
$thief = clone $b;
file_put_contents($links, '{}');
$thief->go($one, '/auth/central.php');
copy("$tmp/links", $links);                             // meanwhile Ken links the site himself
$thief->code('singer@example.org');
check($thief->says('linked to another') && file_get_contents($links) === file_get_contents("$tmp/links"), 'with another account of the site, Ken\'s link stays his');
$b = $new();
$b->go($one, '/music.php'); $b->code('ken@example.org');
$old = json_decode(file_get_contents($links), true);
file_put_contents($links, '{}');
check($who($b, $one) === 'IN ken@example.org', 'and even without the link, what came by multi-site login waits for the passkey');
file_put_contents($links, json_encode($old));

// What multi-site login opened can't leave something that outlasts it.
check(strpos(json_encode($b->addPasskey($one, new Authenticator(-7))), 'rawId') === false && $b->status === 200, 'just after a code he can add a passkey to a site');
$b->go($two, '/auth/central.php?next=/who.php');
$b->open($b->at($two, '/auth/'));
$b->open($b->at($two, '/auth/passkey.php'), '{"op":"register-options"}', ['Content-Type: application/json', 'X-SiteAuth-CSRF: ' . $b->jar[$two]['siteauth-csrf']]);
check($b->status === 400 && $b->says('sign in here with a code'), 'but not to one that multi-site login opened');

// A form, and a script's request, on a page that waits.
$b->open($b->at($one, '/admin.php'), ['x' => 1]);
check($b->status === 403 && $b->says('Nothing was changed') && !$b->saw($id), 'a form sent to an admin page that waits changes nothing and says so');

// Two people in one browser.
$t = $new();
$t->go($one, '/music.php'); $t->code('jeff@example.org');
$t->go($id, '/'); $t->code('jeff@example.org');
$t->go($one, '/auth/central.php'); $t->code('jeff@example.org');
$t->go($one, '/auth/logout.php');
$t->go($id, '/auth/'); $jeff = new Authenticator(-7); $t->addPasskey($id, $jeff);
$t->go($id, '/auth/logout.php'); $t->go($id, '/auth/'); $t->passkey($jeff);
$t->go($one, '/admin.php'); $t->code('ken@example.org');
check($t->says('signed in as someone else'), 'Ken signs in where the central page knows Jeff: he is told, and stays who he is');

// Jeff loses multi-site login.
$configure('one.example', ['users' => ['singer@example.org' => 'music', 'jeff@example.org' => 'sysadmin']] + $sites['one.example']);
$configure('id.example', ['users' => []] + $sites['id.example']);
$j = $new();
$j->go($one, '/admin.php'); $j->code('jeff@example.org');
check($j->body === 'PAGE for jeff@example.org off ' && !isset(json_decode(file_get_contents($links), true)['jeff@example.org']), 'someone who no longer has it is unlinked, and the site is as before for them');
$j->go($one, '/auth/logout.php'); $j->go($one, '/admin.php'); $j->code('jeff@example.org');
check(!$j->saw($id), 'and they don\'t pass the central page any more');
$configure('id.example', $sites['id.example']);

// A site that stops taking it.
$configure('one.example', array_diff_key($sites['one.example'], ['central' => 1]));
check($who($b, $one) === 'OUT', 'a site without it any more doesn\'t keep what it opened');
$configure('one.example', $sites['one.example']);

// The central page is down.
$stop('id.example');
check($who($b, $one) === 'IN ken@example.org', 'with the central page down, he stays signed in where he is');
$b->go($one, '/admin.php');
check($b->status === 503 && $b->says('Not just now'), 'an admin page says that it needs the passkey and can\'t ask for it');
unset($b->jar[$two]['siteauth']);
$b->go($two, '/admin.php');
check($b->says("can't be reached") && $b->says('Send me a code'), 'a site he isn\'t in says so, and offers its own ways');
$b->code('ken@example.org');
check($b->says("your other sites don't know it yet") && $who($b, $two) === 'IN ken@example.org', 'which work');
$serve('id.example');

// What was ended can't be looked up.
rename("$tmp/stage/id.example/.siteauth/id.example/multisite/ended", "$tmp/away");
check($who($b, $one) === 'OUT', 'where the ended sign-ins can\'t be looked up, he counts as signed out');
$b->go($one, '/auth/');
check($b->says("can't check sign-ins"), 'and the page says why');
rename("$tmp/away", "$tmp/stage/id.example/.siteauth/id.example/multisite/ended");
check($who($b, $one) === 'IN ken@example.org', 'readable again, he is back');

$log = preg_grep('/PHP (Warning|Notice|Deprecated|Fatal)|Uncaught/', explode("\n", (string)@file_get_contents("$tmp/log")));
check(!$log, 'PHP complained of nothing' . ($log ? ': ' . implode("\n", array_slice($log, 0, 5)) : ''));
echo $bad ? "\n$bad FAILED\n" : "\nall passed\n";
exit($bad ? 1 : 0);
