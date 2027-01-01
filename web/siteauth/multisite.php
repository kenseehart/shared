<?php
/**
 * Multi-site login: someone with the privilege "multisite" signs in on one of Ken's sites and the others
 * know it. siteauth.php loads this file only where a site's config turns it on ('central', or on the central
 * page itself 'central_of'); everywhere else none of it runs.
 *
 * The central page is a small siteauth site of its own. Its config says who has the privilege and which
 * sites take part. It remembers that a browser is signed in, and answers a site that asks. A trip is the
 * whole page going there and back, which works in every browser:
 *
 *   site     /auth/central.php            sets a cookie for this trip, sends the browser on
 *   central  /auth/central.php?site=...   signs an answer for that site alone, good for a minute and once
 *   site     /auth/central.php?a=...      checks it against the trip's cookie, and signs the person in
 *
 * The answer names nobody. It has a number for the person, another one at every site. Which account that
 * is, the site knows from the first time: the person signed in there once, with the site's own code or
 * passkey, and the site kept the number. What the account may do stays the site's business.
 *
 * A sign-in with a code or passkey at a site counts for the others too: the site vouches for it to the
 * central page, signed, on the way. That opens ordinary pages. The privileges that roles.json lists under
 * "admin" wait until the person has used a passkey on the central page itself within a day, so a site that
 * is broken into can't open the admin pages of the others.
 *
 * Nobody else notices: a site sends a browser to the central page only when its person is linked to it, or
 * when it was used that way here before (a cookie of the site's own). No sign-in page mentions it.
 *
 * Each site and the central page has its own key pair, made on first use in <state_dir>/multisite/. They
 * are all on one hosting account, and read each other's public key, and which sign-ins were ended, there.
 * A site's stage copy has its own state_dir, so its keys, people and answers are of no use to live.
 */
abstract class SiteAuthMulti
{
    const ANSWER_TTL = 60;
    const TRIP_TTL = 600;
    const PASSKEY_GOOD = 86400;         // how long a passkey on the central page opens admin pages
    const STAY = 400 * 86400;           // as long as browsers keep a cookie

    // What siteauth.php asks of whichever half this site is. The defaults: nothing special.

    /** Why the session $s of $account no longer counts ('ended', 'unknown'), or null. */
    public static function endedWhy(array $s, $account) { return null; }
    /** The privileges of $account that wait for a passkey. */
    public static function waiting(array $s, $account) { return []; }
    /** Someone who isn't signed in opens a page for which they must be: sends them on a trip, or returns. */
    public static function comeBack($next) {}
    /** Someone opens a page whose privilege waits for a passkey: sends them for it. */
    public static function askPasskey($next) {}
    /** Would a trip sign this browser in? For the badge, on pages that don't ask for a sign-in. */
    public static function mayComeBack() { return false; }
    /** Where someone goes who just signed in here and was on the way to $next. */
    public static function afterSignIn($next) { return $next; }
    public static function signInEnded(array $s) {}
    public static function signedOut() {}
    /** What the sign-in page says for ?central=$key. */
    public static function message($key) { return ''; }

    // ------------------------------------------------------------------
    // Names and places

    protected static function onStage() { return strpos(SiteAuth::siteHost(), 'stage.') === 0; }

    /** $domain's host name on this tier. */
    protected static function host($domain) { return (self::onStage() ? 'stage.' : '') . $domain; }

    protected static function url($domain)
    {
        $f = SiteAuth::config('site_url');
        return ($f ? $f(self::host($domain)) : 'https://' . self::host($domain)) . SiteAuth::config('auth_path') . '/central.php';
    }

    protected static function dir() { return SiteAuth::config('state_dir') . '/multisite'; }

    /** dir() of another site on this tier. Live, all sites' state is in one folder; each stage site has a home of its own. */
    protected static function dirOf($domain)
    {
        $home = SiteAuth::homeDir();
        return (self::onStage() ? dirname($home) . "/$domain" : $home) . "/.siteauth/$domain/multisite";
    }

    protected static function setUp()
    {
        $dir = self::dir();
        foreach ([$dir, "$dir/ended", "$dir/everywhere", "$dir/used"] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0700) && !is_dir($d)) throw new SiteAuthError("siteauth cannot create $d");
        }
        if (is_file("$dir/key.json")) return;
        SiteAuth::locked("$dir/key.json", 'its multi-site key', function () use ($dir) {
            if (is_file("$dir/key.json")) return;
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            if (!$key || !openssl_pkey_export($key, $pem)) throw new SiteAuthError('siteauth cannot make its multi-site key: ' . openssl_error_string());
            SiteAuth::writeJson("$dir/public.json", ['key' => openssl_pkey_get_details($key)['key']], 'its multi-site key');
            SiteAuth::writeJson("$dir/key.json", ['key' => $pem], 'its multi-site key');
        });
    }

    private static function readKey($file)
    {
        $k = json_decode((string)@file_get_contents($file), true);
        if (!is_array($k) || empty($k['key'])) throw new SiteAuthError("siteauth cannot read $file");
        return $k['key'];
    }

    // ------------------------------------------------------------------
    // Signed messages between a site and the central page, carried by the browser

    /** A message of $kind from here to $domain, good for a minute and once. */
    protected static function signFor($domain, $kind, array $data)
    {
        $data += ['kind' => $kind, 'from' => SiteAuth::siteHost(), 'to' => self::host($domain),
                  'id' => bin2hex(random_bytes(16)), 'exp' => SiteAuth::now() + self::ANSWER_TTL];
        $payload = SiteAuth::b64(json_encode($data));
        if (!openssl_sign('multisite|' . $payload, $sig, self::readKey(self::dir() . '/key.json'), OPENSSL_ALGO_SHA256)) {
            throw new SiteAuthError('siteauth cannot sign for multi-site login: ' . openssl_error_string());
        }
        return $payload . '.' . SiteAuth::b64($sig);
    }

    /** What a message of $kind from $domain to here says, or null if it is not one, is late, or was used before. */
    protected static function signedBy($domain, $kind, $token)
    {
        if (!is_string($token) || substr_count($token, '.') !== 1) return null;
        list($payload, $sig) = explode('.', $token);
        $key = self::readKey(self::dirOf($domain) . '/public.json');
        if (openssl_verify('multisite|' . $payload, (string)SiteAuth::unb64($sig), $key, OPENSSL_ALGO_SHA256) !== 1) return null;
        $d = json_decode((string)SiteAuth::unb64($payload), true);
        if (!is_array($d) || $d['kind'] !== $kind || $d['from'] !== self::host($domain) || $d['to'] !== SiteAuth::siteHost()
            || $d['exp'] < SiteAuth::now()) return null;
        return self::first($d['id'], $d['exp']) ? $d : null;
    }

    /** True the first time $id is seen; it is remembered until $until. */
    private static function first($id, $until)
    {
        $dir = self::dir() . '/used';
        $f = @fopen("$dir/$id", 'x');
        if (!$f) {
            if (is_file("$dir/$id")) return false;
            throw new SiteAuthError("siteauth cannot write to $dir");
        }
        fclose($f);
        touch("$dir/$id", $until + 1);
        SiteAuth::sweep($dir);
        return true;
    }

    // ------------------------------------------------------------------
    // Notes to ourselves, in a cookie nobody else can write

    private static function cookieName($name) { return (SiteAuth::config('cookie_secure') ? '__Host-' : '') . 'siteauth-multi' . $name; }

    protected static function keep($name, array $data, $ttl)
    {
        $payload = SiteAuth::b64(json_encode($data + ['exp' => SiteAuth::now() + $ttl]));
        SiteAuth::setCookie(self::cookieName($name), $payload . '.' . SiteAuth::mac("multi$name|$payload"), $ttl);
    }

    protected static function kept($name)
    {
        $t = (string)SiteAuth::cookie(self::cookieName($name));
        if (substr_count($t, '.') !== 1) return null;
        list($payload, $mac) = explode('.', $t);
        if (!hash_equals(SiteAuth::mac("multi$name|$payload"), $mac)) return null;
        $d = json_decode((string)SiteAuth::unb64($payload), true);
        return is_array($d) && $d['exp'] >= SiteAuth::now() ? $d : null;
    }

    protected static function drop($name)
    {
        if (SiteAuth::cookie(self::cookieName($name))) SiteAuth::setCookie(self::cookieName($name), '', 0);
    }

    protected static function go($url)
    {
        header('Location: ' . $url, true, 303);
        exit;
    }
}

/** A site's half. Config: 'central' => ['domain' => the central page's, 'on' => tiers, 'accept' => whom]. */
final class SiteAuthSite extends SiteAuthMulti
{
    private static $c = null;

    public static function start(array $c)
    {
        if (empty($c['domain']) || !in_array(isset($c['accept']) ? $c['accept'] : '', ['everyone', 'admins', 'nobody'], true)) {
            throw new SiteAuthError("siteauth config: central is ['domain' => ..., 'on' => tiers, 'accept' => 'everyone', 'admins' or 'nobody']");
        }
        self::$c = $c;
        if (!SiteAuth::adminPrivileges()) throw new SiteAuthError('roles.json does not say which privileges are admin');
        self::setUp();
    }

    private static function accepts($account)
    {
        if (self::$c['accept'] === 'admins') return in_array('sysadmin', SiteAuth::config('people')[$account], true);
        return self::$c['accept'] === 'everyone';
    }

    // The accounts here that are linked: [main address => the person's number here]
    private static function linksFile() { return self::dir() . '/links.json'; }

    private static function links()
    {
        if (!is_file(self::linksFile())) return [];
        $l = json_decode((string)@file_get_contents(self::linksFile()), true);
        if (!is_array($l)) throw new SiteAuthError('siteauth cannot read ' . self::linksFile());
        return $l;
    }

    /** False, and nothing changes, if that account or that person is linked already, to another: nobody takes another's place. */
    private static function link($account, $number)
    {
        return SiteAuth::locked(self::linksFile(), 'who is linked', function () use ($account, $number) {
            $l = array_filter(self::links(), function ($a) { return SiteAuth::accountOf($a) === $a; }, ARRAY_FILTER_USE_KEY);
            $has = array_search($number, $l, true);
            if (isset($l[$account]) ? $l[$account] !== $number : $has !== false) {
                error_log("siteauth: $account was not linked: that account or that multi-site login is linked already");
                return false;
            }
            $l[$account] = $number;
            SiteAuth::writeJson(self::linksFile(), $l, 'who is linked');
            return true;
        });
    }

    /** The central page says that this person no longer has multi-site login. */
    private static function unlink($number)
    {
        SiteAuth::locked(self::linksFile(), 'who is linked', function () use ($number) {
            SiteAuth::writeJson(self::linksFile(), array_filter(self::links(), function ($n) use ($number) { return $n !== $number; }), 'who is linked');
        });
    }

    private static function linked($account) { return isset(self::links()[$account]) && self::accepts($account); }

    public static function endedWhy(array $s, $account)
    {
        if (empty($s['m'])) return null;                        // signed in here, not by a trip
        if (!self::accepts($account)) return 'ended';
        $dir = self::dirOf(self::$c['domain']);
        $why = SiteAuth::isMarked("$dir/ended", $s['m']['h']) ?: SiteAuth::isMarked("$dir/everywhere", $s['m']['n']);
        if ($why === 'ended' && !is_file("$dir/ended/{$s['m']['h']}")) {        // all that were begun by then
            return (int)file_get_contents("$dir/everywhere/{$s['m']['n']}") >= $s['m']['t'] ? 'ended' : null;
        }
        return $why;
    }

    public static function waiting(array $s, $account)
    {
        if (empty($s['m']) && !self::linked($account) || self::passkeyAt($s) > SiteAuth::now() - self::PASSKEY_GOOD) return [];
        return SiteAuth::adminPrivileges();
    }

    private static function passkeyAt(array $s) { return empty($s['m']) ? 0 : $s['m']['pk']; }

    // ------------------------------------------------------------------
    // Setting out

    public static function mayComeBack() { return self::kept('-used') !== null; }

    public static function comeBack($next)
    {
        if (!self::mayComeBack() || !self::pageOpened()) return;
        self::go(self::trip($next) ?: self::signInPage('down', $next));
    }

    /** A page being opened can go on a trip. A script's request couldn't follow, and a form would lose what it holds. */
    private static function pageOpened()
    {
        return $_SERVER['REQUEST_METHOD'] === 'GET' && ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate') === 'navigate';
    }

    public static function askPasskey($next)
    {
        if (!self::pageOpened()) {
            http_response_code(403);
            SiteAuth::page('Your passkey first', '<p>Nothing was changed. This needs your passkey once a day: open the page again in a new tab, use your passkey, then come back here and repeat this.</p>');
            exit;
        }
        $url = self::trip($next, ['want' => 'admin']);
        if ($url) self::go($url);
        http_response_code(503);
        SiteAuth::page('Not just now', '<p>This page needs your passkey, which is checked on <b>' . SiteAuth::h(self::host(self::$c['domain']))
            . '</b>. That page can\'t be reached just now, so admin pages stay closed. Please try again later.</p>');
        exit;
    }

    public static function afterSignIn($next)
    {
        $new = self::kept('-link');
        self::drop('-link');
        $account = SiteAuth::user()['email'];
        if ($new !== null) {
            if (!self::accepts($account)) return self::signInPage('refused', $next);
            if (!self::link($account, $new['n'])) return self::signInPage('taken', $next);
        }
        if (!self::linked($account)) return $next;
        return self::trip($next) ?: 'central.php?note=down&next=' . rawurlencode($next);
    }

    /** The address that starts a trip, or null if the central page is down (and the log says so). */
    private static function trip($next, array $more = [])
    {
        if (!self::up()) return null;
        $id = bin2hex(random_bytes(16));
        $more += ['want' => 'any', 'quiet' => false, 'vouch' => null];
        self::keep('-trip-' . substr($id, 0, 8), ['id' => $id, 'next' => $next, 'quiet' => $more['quiet'], 'want' => $more['want'], 'vouched' => $more['vouch'] !== null], self::TRIP_TTL);
        return self::url(self::$c['domain']) . '?' . http_build_query(['site' => SiteAuth::config('domain'), 'trip' => $id, 'want' => $more['want']]
            + ($more['vouch'] !== null ? ['vouch' => $more['vouch']] : []));
    }

    private static function up()
    {
        $url = self::url(self::$c['domain']) . '?ping=1';
        $f = SiteAuth::config('http_get');
        if ($f) return $f($url) === 'ok';
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6]);
        $ok = curl_exec($ch) === 'ok' && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        if (!$ok) error_log("siteauth: $url doesn't answer: " . (curl_error($ch) ?: 'HTTP ' . curl_getinfo($ch, CURLINFO_HTTP_CODE)));
        curl_close($ch);
        return $ok;
    }

    private static function signInPage($why, $next)
    {
        return SiteAuth::config('auth_path') . '/?' . http_build_query(($why ? ['central' => $why] : []) + ['next' => $next]);
    }

    public static function message($key)
    {
        $m = [
            'down' => "Your multi-site login can't be reached just now. Sign in here with a code or passkey.",
            'link' => 'Sign in here once more. That links this site to your multi-site login, and it is the only time.',
            'refused' => "This site doesn't take a multi-site login for that account.",
            'taken' => 'That account, or your multi-site login, is linked to another one here already. Nothing was changed.',
            'late' => "Your multi-site login didn't finish. Please try again, or sign in here.",
        ];
        return isset($m[$key]) ? $m[$key] : '';
    }

    public static function signedOut()
    {
        self::drop('-used');         // or the next page would sign them in again
        self::drop('-link');
    }

    // ------------------------------------------------------------------
    // auth/central.php: starts a trip, or ends one

    public static function handle()
    {
        $next = SiteAuth::safeNext(isset($_GET['next']) ? $_GET['next'] : '/');
        if (isset($_GET['a'])) self::go(self::arrive($_GET['a']));
        if (isset($_GET['note'])) {
            SiteAuth::page('Signed in', "<p>You're signed in here. Your multi-site login can't be reached just now, so your other sites don't know it yet.</p>"
                . '<p><a href="' . SiteAuth::h($next) . '">Continue</a></p>');
            exit;
        }
        $quiet = isset($_GET['quiet']);
        $url = self::trip($next, ['quiet' => $quiet]);
        if ($url === null && $quiet) self::drop('-used');        // this page doesn't need them signed in, and must not try again at once
        self::go($url ?: ($quiet ? $next : self::signInPage('down', $next)));
    }

    /** Where to go on. */
    private static function arrive($token)
    {
        $d = self::signedBy(self::$c['domain'], 'answer', $token);
        $trip = null;
        if ($d !== null) {
            $name = '-trip-' . substr($d['trip'], 0, 8);
            $trip = self::kept($name);
            self::drop($name);
        }
        if ($trip === null || !hash_equals($trip['id'], $d['trip'])) return SiteAuth::user() ? '/' : self::signInPage('late', '/');
        $next = $trip['next'];
        if (!empty($d['gone'])) self::unlink($d['gone']);
        $u = SiteAuth::user();
        $s = SiteAuth::session();
        $justHere = $u && empty($s['m']) && max($s['proof'], $s['pk']) > SiteAuth::now() - self::TRIP_TTL;

        if ($d['n'] === null) {                                 // nobody is signed in there, in this browser
            if ($justHere && self::linked($u['email']) && !$trip['vouched']) {
                $vouch = self::signFor(self::$c['domain'], 'vouch', ['n' => self::links()[$u['email']], 'ask' => $d['ask']]);
                return self::trip($next, ['vouch' => $vouch]) ?: 'central.php?note=down&next=' . rawurlencode($next);
            }
            self::drop('-used');
            return $u || $trip['quiet'] ? $next : self::signInPage('', $next);
        }

        $account = array_search($d['n'], self::links(), true);
        $known = $account !== false && SiteAuth::accountOf($account) === $account;
        if ($trip['quiet'] && !($known && self::accepts($account))) {
            self::drop('-used');
            return $next;
        }
        if (!$known) {
            if (self::$c['accept'] === 'nobody') return self::signInPage('refused', $next);
            SiteAuth::signOut();
            self::keep('-link', ['n' => $d['n']], self::TRIP_TTL);
            return self::signInPage('link', $next);
        }
        if (!self::accepts($account)) return self::signInPage('refused', $next);
        if ($justHere && $u['email'] !== $account) {            // who signed in here just now stays who they are
            if ($trip['want'] !== 'admin') return $next;
            SiteAuth::page('Someone else', '<p>You are signed in here as <b>' . SiteAuth::h($u['email']) . '</b>, but on <b>' . SiteAuth::h(self::host(self::$c['domain']))
                . '</b> this browser is signed in as someone else, so your passkey can\'t be asked for. Sign out there first.</p>');
            exit;
        }
        $same = $u && $u['email'] === $account;
        SiteAuth::startSession($same ? $s['e'] : $account, $same ? $s['proof'] : 0,
            ['m' => ['n' => $d['n'], 'h' => $d['h'], 't' => $d['t'], 'pk' => $d['pk']]] + ($same ? ['pk' => $s['pk']] : []), $same ? $s['off'] : []);
        self::keep('-used', [], self::STAY);
        return $next;
    }
}

/** The central page's half. Config: 'central_of' => [domain => the site's name]. */
final class SiteAuthCentral extends SiteAuthMulti
{
    private static $sites = null;

    public static function start(array $sites)
    {
        self::$sites = $sites;
        self::setUp();
    }

    /** $person's number at $site: theirs for good, and nothing another site could recognize. */
    private static function number($person, $site) { return substr(SiteAuth::mac("number|$person|$site"), 0, 32); }

    /** The name by which $site knows the sign-in $s here, so that it can be ended there. */
    private static function handleOf(array $s, $site) { return substr(SiteAuth::mac("sign-in|{$s['s']}|$site"), 0, 32); }

    public static function endedWhy(array $s, $account)
    {
        $file = self::dir() . '/everywhere/' . self::number($account, '');
        $why = SiteAuth::isMarked(dirname($file), basename($file));
        return $why === 'ended' && (int)file_get_contents($file) < $s['at'] ? null : $why;
    }

    public static function signInEnded(array $s)
    {
        foreach (self::$sites as $site => $name) SiteAuth::mark(self::dir() . '/ended', self::handleOf($s, $site), SiteAuth::now() + self::STAY);
    }

    private static function endEverywhere($account)
    {
        foreach (array_merge([''], array_keys(self::$sites)) as $site) {
            SiteAuth::mark(self::dir() . '/everywhere', self::number($account, $site), SiteAuth::now() + self::STAY);
        }
        SiteAuth::signOut();
    }

    private static function passkeyFresh(array $s) { return $s['pk'] > SiteAuth::now() - self::PASSKEY_GOOD; }

    /** auth/central.php: a site asks who this is. */
    public static function handle()
    {
        if (isset($_GET['ping'])) {
            header('Content-Type: text/plain');
            echo 'ok';
            exit;
        }
        $site = isset($_GET['site']) ? $_GET['site'] : '';
        $trip = isset($_GET['trip']) ? $_GET['trip'] : '';
        $want = isset($_GET['want']) ? $_GET['want'] : '';
        if (!is_string($site) || !isset(self::$sites[$site]) || !is_string($trip) || !preg_match('/^[a-f0-9]{32}$/', $trip) || !in_array($want, ['any', 'admin'], true)) {
            http_response_code(400);
            SiteAuth::page('Not a sign-in', '<p>That address is not complete. <a href="/">Your sign-in</a></p>');
            exit;
        }
        $gone = isset($_GET['vouch']) ? self::takeVouch($site, $_GET['vouch']) : null;

        $s = SiteAuth::session();
        if ($s === null || !SiteAuth::can('multisite')) {
            if ($s !== null && !self::has(SiteAuth::user()['email'])) $gone = self::number(SiteAuth::user()['email'], $site);
            if ($want === 'admin' && $gone === null) self::passkeyPage($site);
            $ask = bin2hex(random_bytes(16));
            self::keep('-ask', ['ask' => $ask], self::TRIP_TTL);
            self::go(self::url($site) . '?a=' . self::signFor($site, 'answer', ['trip' => $trip, 'n' => null, 'ask' => $ask, 'gone' => $gone]));
        }
        if ($want === 'admin' && !self::passkeyFresh($s)) self::passkeyPage($site);
        SiteAuth::renewSession();
        $person = SiteAuth::user()['email'];
        self::go(self::url($site) . '?a=' . self::signFor($site, 'answer', ['trip' => $trip, 'n' => self::number($person, $site),
            'h' => self::handleOf($s, $site), 't' => SiteAuth::now(), 'pk' => $s['pk']]));
    }

    private static function has($person)
    {
        $people = SiteAuth::config('people');
        return isset($people[$person]) && in_array('multisite', SiteAuth::privilegesOf($people[$person]), true);
    }

    /**
     * $site says that whoever has this number there just signed in, in this browser (it knows what we asked it).
     * Signs them in here too. Returns the number if nobody with multi-site login has it, else null.
     */
    private static function takeVouch($site, $token)
    {
        $ask = self::kept('-ask');
        self::drop('-ask');
        $d = self::signedBy($site, 'vouch', $token);
        if ($d === null || $ask === null || !hash_equals($ask['ask'], $d['ask']) || SiteAuth::session() !== null) return null;
        foreach (array_keys(SiteAuth::config('people')) as $person) {
            if (self::has($person) && hash_equals(self::number($person, $site), (string)$d['n'])) {
                SiteAuth::startSession($person, 0);
                return null;
            }
        }
        return (string)$d['n'];
    }

    private static function passkeyPage($site)
    {
        SiteAuth::page('Your passkey', '<p>' . SiteAuth::h(self::$sites[$site]) . ' asks for your passkey before its admin pages. Once a day does for all your sites.</p>'
            . SiteAuth::passkeyButton('Use my passkey', $_SERVER['REQUEST_URI'])
            . '<p class="muted">No passkey for this page yet? <a href="/">Add one here</a>, then open the admin page again.</p>');
        exit;
    }

    /** The central page itself, for its index.php: the sites, and signing out of them all. */
    public static function home()
    {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && SiteAuth::csrfOk() && isset($_POST['everywhere']) && SiteAuth::user()) {
            self::endEverywhere(SiteAuth::user()['email']);
            SiteAuth::page('Signed out everywhere', '<p>Every sign-in that came from this page has ended, on all your sites and in every browser.</p><p><a href="/auth/">Sign in again</a></p>');
            exit;
        }
        $me = SiteAuth::requirePrivilege('multisite');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        $rows = '';
        foreach (self::$sites as $site => $name) {
            $rows .= '<li><a href="' . SiteAuth::h(self::url($site)) . '">' . SiteAuth::h($name) . '</a> <span class="muted">' . SiteAuth::h(self::host($site)) . '</span></li>';
        }
        $n = count(SiteAuth::passkeysOf($me['email']));
        SiteAuth::page('Your sites', '<p class="who">Signed in as <b>' . SiteAuth::h($me['email']) . '</b>. <a href="/auth/logout.php">Sign out</a></p>'
            . '<p>Open one here and you are signed in there. The first time, the site asks you to sign in once more.</p><ul class="keys">' . $rows . '</ul>'
            . '<h2>Passkey</h2><p>' . ($n ? 'You have ' . ($n === 1 ? 'a passkey' : "$n passkeys") . ' here. <a href="/auth/">See or change</a>'
                : 'You have no passkey here yet. Admin pages ask for it once a day. <a href="/auth/">Add one</a>') . '</p>'
            . '<h2>Sign out everywhere</h2><p class="muted">Ends every sign-in that came from this page, on all your sites and in every browser.</p>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . SiteAuth::h(SiteAuth::csrfToken()) . '"><button name="everywhere" value="1">Sign out everywhere</button></form>');
    }
}
