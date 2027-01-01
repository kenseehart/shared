<?php
/**
 * siteauth: role-based sign-in for Ken's PHP-capable static sites (A2).
 *
 * One copy of this file serves every site. A site keeps a small config
 * (its name, its people and their roles) and calls:
 *
 *   require __DIR__ . '/lib/siteauth.php';
 *   SiteAuth::boot(require __DIR__ . '/config.php');
 *   SiteAuth::requirePrivilege('music');     // gate a page
 *
 * Sign-in is a six-digit code mailed to the person's address, a passkey
 * (WebAuthn; add one after signing in), or Sign in with Google when the site
 * has a Google client: no passwords to keep or leak. Each way proves an email
 * address; the site's own config decides whose account that is and what it may do. An account can have
 * more than one address (more_emails, and with add_emails those the person added): any of them signs in to it. The session is a cookie signed with a key that lives
 * outside the web root; roles are looked up on every request, so removing
 * someone from the config takes effect at once.
 *
 * A signed-in person can switch off privileges they hold, to see the site as
 * others do, and back on again. The choice is part of the signed session, so
 * it is this browser's, and signing in again starts with everything on. What
 * counts everywhere (user(), can(), me.php) is what the roles give minus what
 * is switched off: it can only take away.
 *
 * Roles and privileges come from roles.json (the shared role model). Its
 * "sites" says which privileges each website uses. That decides what a site
 * lists and which roles it may give, never what a role grants. Anything it
 * leaves out is an error, not a guess.
 * PHP 7.4 or later, no extensions beyond the standard build.
 */

final class SiteAuthError extends RuntimeException {}

final class SiteAuth
{
    const CODE_TTL = 600;          // a code is good for 10 minutes
    const CODE_TRIES = 5;          // wrong guesses before a code is void
    const RESEND_AFTER = 60;       // seconds between codes to one address
    const CODES_PER_HOUR = 5;
    const PROOF_TTL = 900;         // adding or removing an address needs a code (or Google) sign-in this recent
    const ADDED_MAX = 5;           // addresses a person can add to their account

    /** @var array */
    private static $cfg = null;
    /** @var array */
    private static $model = null;
    /** @var string */
    private static $secret = null;
    /** @var array|null|false  false = not looked up yet */
    private static $user = false;
    /** @var string|null  why a session that was sent doesn't count: 'ended', or 'unknown' when that can't be looked up */
    private static $why = null;
    /** @var string|null  the class in multisite.php that does this site's part of multi-site login; null: it takes no part */
    private static $multi = null;

    // ------------------------------------------------------------------
    // Setup

    /**
     * $config keys:
     *   site_name   "Center for the Holy Light"
     *   domain      "centerfortheholylight.org"
     *   users       [email => role or [roles]] for this site
     *   sysadmins   [email, ...]: every privilege (optional)
     *   more_emails [email => [more addresses of the same account]] (optional). The key is the account's
     *               main address, the one in users or sysadmins: it names the account everywhere
     *               (user()['email'], and so whatever a site stores per person).
     *   add_emails  true: signed-in people can add more addresses to their own account on the sign-in page, each
     *               confirmed by a code mailed to it (default false). Kept in <state_dir>/added-emails.json; what
     *               this config says about an address goes before it.
     *   state_dir   where the signing key and pending codes live; must be
     *               outside the web root (default: ~/.siteauth/<domain>)
     *   roles_file  default: roles.json next to this file
     *   auth_path   URL of the sign-in pages (default "/auth")
     *   mail_from   default "no-reply@<domain>"
     *   session_days default 30: how long a sign-in lasts
     *   session_renew true: every visit starts those days again, so only someone who stays away that long has
     *               to sign in again (default false). Browsers keep a cookie 400 days at most.
     *   mailer      optional callable($to, $subject, $body): bool (tests)
     *   now         optional callable(): int (tests)
     *   cookies     optional array to read cookies from (tests)
     *   cookie_secure false only for a local http test server
     *   google      optional ['client_id' => ..., 'client_secret' => ...]; if
     *               absent, <state_dir>/google.json is read. No client, no button.
     *   http_post   optional callable($url, array $form): ?string (tests)
     *   central     optional, multi-site login (multisite.php): ['domain' => "id.agi.green", 'on' => ['stage'] or
     *               ['stage', 'live'], 'accept' => 'everyone' who has it, only this site's 'admins', or 'nobody'].
     *               The central page itself has central_of instead: [domain => name] of the sites that take part.
     *   site_url    optional callable($host): string, the start of its addresses (tests)
     *   http_get    optional callable($url): ?string (tests)
     */
    public static function boot(array $config)
    {
        foreach (['site_name', 'domain'] as $k) {
            if (empty($config[$k])) throw new SiteAuthError("siteauth config is missing $k");
        }
        if (!isset($config['users']) || !is_array($config['users'])) {
            throw new SiteAuthError('siteauth config needs users (email => role)');
        }
        $domain = strtolower($config['domain']);
        if (!preg_match('/^[a-z0-9.-]+$/', $domain)) {
            throw new SiteAuthError("siteauth domain is not a host name: $domain");
        }
        $home = self::homeDir();
        $config += [
            'sysadmins' => [],
            'more_emails' => [],
            'add_emails' => false,
            'state_dir' => $home . '/.siteauth/' . $domain,
            'roles_file' => __DIR__ . '/roles.json',
            'auth_path' => '/auth',
            'mail_from' => 'no-reply@' . $domain,
            'session_days' => 30,
            'session_renew' => false,
            'mailer' => null,
            'now' => null,
            'cookies' => null,
            'cookie_secure' => true,
            'google' => null,
            'http_post' => null,
            'central' => null,
            'central_of' => null,
            'site_url' => null,
            'http_get' => null,
        ];
        self::$cfg = $config;
        self::$model = self::loadModel($config['roles_file']);
        if (!isset(self::$model['sites'][$domain])) {
            throw new SiteAuthError("{$config['roles_file']} does not say which privileges $domain uses (sites)");
        }
        self::$cfg['people'] = self::people($config['users'], $config['sysadmins']);
        self::$cfg['listed'] = self::accounts(self::$cfg['people'], $config['more_emails']);
        self::$secret = self::loadSecret($config['state_dir']);
        self::useAdded($config['add_emails'] ? self::readAdded() : []);
        if (self::$cfg['google'] === null) {
            $g = @file_get_contents(self::$cfg['state_dir'] . '/google.json');
            $g = $g ? json_decode($g, true) : null;
            self::$cfg['google'] = is_array($g) ? $g : [];
        }
        self::$user = false;
        self::$why = null;
        self::$multi = null;
        $half = null;
        if ($config['central_of'] !== null) {
            $half = 'SiteAuthCentral';
        } elseif ($config['central'] !== null) {
            $on = isset($config['central']['on']) ? (array)$config['central']['on'] : [];
            if (!$on || array_diff($on, ['stage', 'live'])) throw new SiteAuthError("siteauth config: central needs on => ['stage', 'live'] or one of them");
            if (in_array(self::siteHost() === $domain ? 'live' : 'stage', $on, true)) $half = 'SiteAuthSite';
        }
        if ($half) {
            require_once __DIR__ . '/multisite.php';
            $half::start($half === 'SiteAuthCentral' ? $config['central_of'] : $config['central']);
            self::$multi = $half;
        }
    }

    public static function config($key) { return self::$cfg[$key]; }

    public static function homeDir()
    {
        // The web root is ~/<domain> on A2; its parent is the account home.
        $docroot = isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '';
        if ($docroot !== '' && is_dir($docroot)) {
            return dirname(rtrim($docroot, '/'));
        }
        $home = getenv('HOME');
        if ($home) return rtrim($home, '/');
        throw new SiteAuthError('siteauth cannot find the account home; set state_dir');
    }

    private static function loadModel($file)
    {
        $raw = @file_get_contents($file);
        if ($raw === false) throw new SiteAuthError("siteauth cannot read $file");
        $m = json_decode($raw, true);
        if (!is_array($m) || !isset($m['roles'], $m['privileges'])) {
            throw new SiteAuthError("$file is not a role model");
        }
        $m += ['aliases' => [], 'sites' => [], 'admin' => []];
        foreach ($m['admin'] as $p) {
            if (!isset($m['privileges'][$p])) throw new SiteAuthError("admin names the unknown privilege $p");
        }
        foreach ($m['roles'] as $role => $privs) {
            foreach ($privs as $p) {
                if ($p !== '*' && !isset($m['privileges'][$p])) {
                    throw new SiteAuthError("role $role names the unknown privilege $p");
                }
            }
        }
        $used = [];
        foreach ($m['sites'] as $site => $privs) {
            foreach ($privs as $p) {
                if (!isset($m['privileges'][$p])) throw new SiteAuthError("site $site names the unknown privilege $p");
                $used[$p] = true;
            }
        }
        $lost = array_diff_key($m['privileges'], $used);
        if ($lost) throw new SiteAuthError("$file puts these privileges on no site: " . implode(', ', array_keys($lost)));
        return $m;
    }

    private static function canonicalRole($role)
    {
        $r = strtolower(trim($role));
        if (isset(self::$model['aliases'][$r])) $r = self::$model['aliases'][$r];
        if (!isset(self::$model['roles'][$r])) {
            throw new SiteAuthError("unknown role \"$role\"; roles are " . implode(', ', array_keys(self::$model['roles'])));
        }
        return $r;
    }

    /** The privileges this website uses (roles.json, sites), in the model's order. */
    public static function sitePrivileges()
    {
        return array_values(array_intersect(array_keys(self::$model['privileges']), self::$model['sites'][strtolower(self::$cfg['domain'])]));
    }

    /** The privileges that open admin pages (roles.json, admin): multi-site login asks for a passkey before those. */
    public static function adminPrivileges() { return self::$model['admin']; }

    /** A role this site may give: known, and every privilege it carries is one the site uses. */
    private static function siteRole($role)
    {
        $r = self::canonicalRole($role);
        $privs = self::$model['roles'][$r];
        $not = array_diff($privs, self::sitePrivileges(), ['*']);
        if ($not) {
            throw new SiteAuthError("role \"$role\" is not one of " . self::$cfg['domain'] . "'s: roles.json does not put "
                . implode(', ', $not) . ' on this site');
        }
        return $r;
    }

    /** email => [roles], sysadmins merged in. */
    private static function people(array $users, array $sysadmins)
    {
        $out = [];
        foreach ($users as $email => $roles) {
            $e = self::normalEmail($email);
            if ($e === null) throw new SiteAuthError("not an email address: $email");
            foreach ((array)$roles as $r) $out[$e][] = self::siteRole($r);
        }
        foreach ($sysadmins as $email) {
            $e = self::normalEmail($email);
            if ($e === null) throw new SiteAuthError("not an email address: $email");
            $out[$e][] = 'sysadmin';
        }
        foreach ($out as $e => $rs) $out[$e] = array_values(array_unique($rs));
        return $out;
    }

    /**
     * every address that signs in => the main address of its account. An address on two accounts, or given
     * to an account that isn't in users or sysadmins, is an error: whose it is is never guessed.
     */
    private static function accounts(array $people, $more)
    {
        if (!is_array($more)) throw new SiteAuthError('siteauth config: more_emails is a list of email => [more addresses]');
        $of = [];
        foreach ($people as $main => $roles) $of[$main] = $main;
        foreach ($more as $email => $extra) {
            $main = self::normalEmail($email);
            if ($main === null) throw new SiteAuthError("not an email address: $email");
            if (!isset($people[$main])) throw new SiteAuthError("more_emails: $main is not the main address of an account here (users, sysadmins)");
            foreach ((array)$extra as $a) {
                $e = self::normalEmail($a);
                if ($e === null) throw new SiteAuthError("not an email address: $a");
                if (isset($people[$e])) throw new SiteAuthError("more_emails: $e, given to $main, is an account of its own here");
                if (isset($of[$e])) throw new SiteAuthError("more_emails: $e is given to both {$of[$e]} and $main");
                $of[$e] = $main;
            }
        }
        return $of;
    }

    /** The main address of the account that $email signs in to, or null if it has no access here. */
    public static function accountOf($email)
    {
        $e = self::normalEmail($email);
        return $e !== null && isset(self::$cfg['account_of'][$e]) ? self::$cfg['account_of'][$e] : null;
    }

    private static function normalEmail($email)
    {
        $e = strtolower(trim((string)$email));
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
    }

    private static function loadSecret($dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new SiteAuthError("siteauth cannot create its state directory");
        }
        @chmod($dir, 0700);
        foreach (['codes', 'ended'] as $d) if (!is_dir("$dir/$d")) @mkdir("$dir/$d", 0700);
        $file = "$dir/secret";
        $s = @file_get_contents($file);
        if ($s === false || strlen($s) < 32) {
            $s = bin2hex(random_bytes(32));
            $fh = @fopen($file, 'x');               // never overwrite a key another request just made
            if ($fh) {
                fwrite($fh, $s);
                fclose($fh);
                @chmod($file, 0600);
            } else {
                $s = @file_get_contents($file);
                if ($s === false || strlen($s) < 32) throw new SiteAuthError('siteauth cannot store its signing key');
            }
        }
        return $s;
    }

    // "__Host-" cookies are HTTPS-only, this host only, path /.
    private static function sessionCookie() { return self::$cfg['cookie_secure'] ? '__Host-siteauth' : 'siteauth'; }
    private static function csrfCookie() { return self::$cfg['cookie_secure'] ? '__Host-siteauth-csrf' : 'siteauth-csrf'; }

    public static function now()
    {
        $f = self::$cfg['now'];
        return $f ? (int)$f() : time();
    }

    public static function cookie($name)
    {
        $jar = self::$cfg['cookies'] !== null ? self::$cfg['cookies'] : $_COOKIE;
        return isset($jar[$name]) ? (string)$jar[$name] : null;
    }

    // ------------------------------------------------------------------
    // Who is signed in, and what may they do

    public static function privilegesOf(array $roles)
    {
        $privs = [];
        foreach ($roles as $r) {
            foreach (self::$model['roles'][$r] as $p) {
                if ($p === '*') return array_keys(self::$model['privileges']);
                $privs[$p] = true;
            }
        }
        return array_keys($privs);
    }

    /**
     * ['email', 'signed_in_with', 'roles', 'privileges', 'off'] or null. email: the account's main address,
     * whichever of its addresses was used, so store and compare by it. signed_in_with: the one that was. privileges: what this person may do now, so
     * without the ones they switched off. off: those, of the ones their roles give them. Decide by
     * privileges (or can()), never by roles: a role stays listed while its privileges are off.
     * needs_passkey, with multi-site login: privileges they get back with their passkey (requirePrivilege asks for it).
     */
    public static function user()
    {
        if (self::$user !== false) return self::$user;
        self::$user = null;
        $s = self::session();
        if ($s !== null) {
            $account = self::accountOf($s['e']);
            $roles = self::$cfg['people'][$account];
            $held = self::privilegesOf($roles);
            $wait = self::$multi ? array_intersect($held, (self::$multi)::waiting($s, $account)) : [];
            self::$user = ['email' => $account, 'signed_in_with' => $s['e'], 'roles' => $roles,
                           'privileges' => array_values(array_diff($held, $s['off'], $wait)),
                           'off' => array_values(array_intersect($held, $s['off']))];
            if ($wait) self::$user['needs_passkey'] = array_values(array_diff($wait, $s['off']));
        }
        return self::$user;
    }

    /** The signed-in person's verified session, or null (nobody, no longer in the config, or ended). */
    public static function session()
    {
        self::$why = null;
        $s = self::verifySession(self::cookie(self::sessionCookie()));
        if ($s === null || self::accountOf($s['e']) === null || !self::holds($s['e'], $s['iat'])) return null;
        self::$why = self::isMarked(self::$cfg['state_dir'] . '/ended', $s['s']);
        if (self::$why === null && self::$multi) self::$why = (self::$multi)::endedWhy($s, self::accountOf($s['e']));
        if (self::$why === null && !self::$multi && !empty($s['m'])) self::$why = 'ended';      // from multi-site login, which this site no longer takes
        return self::$why === null ? $s : null;
    }

    /**
     * 'ended' if $name is marked in $dir, null if it isn't, 'unknown' if that can't be told: then the sign-in
     * doesn't count, and the sign-in page says why.
     */
    public static function isMarked($dir, $name)
    {
        if (!is_dir($dir) || !is_readable($dir) || !is_executable($dir)) {
            error_log("siteauth: cannot read $dir, so no sign-in counts");
            return 'unknown';
        }
        return is_file("$dir/$name") ? 'ended' : null;
    }

    /** Marks $name in $dir until $until, and clears the marks whose time is over. A mark's file time is when it is over. */
    public static function mark($dir, $name, $until)
    {
        $tmp = "$dir/." . bin2hex(random_bytes(8));
        if (@file_put_contents($tmp, (string)self::now()) === false || !@touch($tmp, $until) || !@rename($tmp, "$dir/$name")) {
            @unlink($tmp);
            throw new SiteAuthError('siteauth cannot record that a sign-in ended');
        }
        self::sweep($dir);
    }

    public static function sweep($dir)
    {
        foreach (scandir($dir) as $f) {
            if ($f[0] !== '.' && @filemtime("$dir/$f") < self::now()) @unlink("$dir/$f");
        }
    }

    /** What a session made from $s keeps of the sign-in itself. */
    private static function signInOf(array $s)
    {
        return array_intersect_key($s, ['s' => 1, 'at' => 1, 'pk' => 1, 'm' => 1]);
    }

    // ------------------------------------------------------------------
    // Switching one's own privileges off and on

    /** This site's privileges that the signed-in person's roles give: [['key', 'description', 'on'], ...]. */
    public static function heldPrivileges()
    {
        $u = self::user();
        if ($u === null) return [];
        $out = [];
        foreach (self::sitePrivileges() as $key) {
            $description = self::$model['privileges'][$key];
            $on = in_array($key, $u['privileges'], true) || in_array($key, isset($u['needs_passkey']) ? $u['needs_passkey'] : [], true);
            if ($on || in_array($key, $u['off'], true)) $out[] = ['key' => $key, 'description' => $description, 'on' => $on];
        }
        return $out;
    }

    /**
     * Switches off exactly $off, of this site's privileges that the signed-in person holds; every other
     * one of those is on. One they hold that this site doesn't list stays as it was, unless $off names it.
     * Naming one they don't hold is refused. The session keeps its expiry and its proof.
     */
    public static function setPrivilegesOff(array $off)
    {
        $s = self::session();
        if ($s === null) throw new SiteAuthError('Sign in first.');
        $held = self::privilegesOf(self::$cfg['people'][self::accountOf($s['e'])]);
        foreach ($off as $p) {
            if (!is_string($p) || !in_array($p, $held, true)) throw new SiteAuthError("That is not a privilege you hold.");
        }
        $unlisted = array_diff(array_intersect($held, $s['off']), self::sitePrivileges());
        self::setCookie(self::sessionCookie(), self::makeSession($s['e'], array_merge($off, $unlisted), $s['exp'], $s['proof'], self::signInOf($s)), $s['exp'] - self::now());
        self::$user = false;
    }

    public static function can($privilege)
    {
        if (!isset(self::$model['privileges'][$privilege])) {
            throw new SiteAuthError("unknown privilege $privilege");
        }
        if (!in_array($privilege, self::sitePrivileges(), true)) {     // the page works by it, the list wouldn't show it
            throw new SiteAuthError("roles.json does not put the privilege $privilege on " . self::$cfg['domain']);
        }
        $u = self::user();
        return $u !== null && in_array($privilege, $u['privileges'], true);
    }

    /** Gate a page: sends to sign-in, or answers 403, and exits. */
    public static function requirePrivilege($privilege)
    {
        if (self::can($privilege)) return self::user();
        self::noStore();
        $next = self::safeNext(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/');
        $u = self::user();
        if ($u === null) {
            if (self::$multi) (self::$multi)::comeBack($next);
            header('Location: ' . self::$cfg['auth_path'] . '/?next=' . rawurlencode($next), true, 302);
            exit;
        }
        if (in_array($privilege, isset($u['needs_passkey']) ? $u['needs_passkey'] : [], true)) (self::$multi)::askPasskey($next);
        http_response_code(403);
        if (in_array($privilege, $u['off'], true)) {
            self::page('Switched off', '<p>You switched off the privilege this page needs: <b>'
                . self::h(self::$model['privileges'][$privilege]) . '</b>.</p><p><a href="' . self::h(self::$cfg['auth_path'])
                . '/?next=' . self::h(rawurlencode($next)) . '#privileges">Your privileges</a></p><p><a href="'
                . self::h(self::$cfg['auth_path']) . '/logout.php">Sign out</a></p>');
            exit;
        }
        self::page('Not available', '<p>You are signed in as <b>' . self::h($u['email']) . '</b>, but this page needs the <b>'
            . self::h($privilege) . '</b> privilege. Ask a sysadmin to add it.</p>'
            . '<p><a href="' . self::h(self::$cfg['auth_path']) . '/logout.php">Sign out</a></p>');
        exit;
    }

    // ------------------------------------------------------------------
    // Session cookie: base64url(json) . "." . base64url(hmac)

    public static function b64($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    public static function unb64($s) { return base64_decode(strtr($s, '-_', '+/'), true); }

    /**
     * The session holds the address that signed in, not its account, so taking an address off an account
     * ends what it signed in to.
     * $off: the privileges this session has switched off. $exp: when it ends (default: session_days from now).
     * $proof: when a code or Google last showed that this person reads $email's mail, 0 for not in this session.
     * $signIn: the sign-in it is from: 's' its number, by which it can be ended, 'at' when it was, 'pk' when a
     * passkey was used here, 'm' what the central page said of it (multisite.php). Default: a new one, now.
     */
    public static function makeSession($email, array $off = [], $exp = null, $proof = 0, array $signIn = [])
    {
        $now = self::now();
        $data = ['e' => $email, 'iat' => $now, 'exp' => $exp !== null ? $exp : $now + 86400 * self::$cfg['session_days']]
            + $signIn + ['s' => bin2hex(random_bytes(16)), 'at' => $now];
        if ($off) $data['off'] = array_values(array_unique($off));
        if ($proof) $data['proof'] = $proof;
        $payload = self::b64(json_encode($data));
        return $payload . '.' . self::b64(hash_hmac('sha256', 'session|' . $payload, self::$secret, true));
    }

    /** ['e' => email, 'iat' => when it was made, 'exp', 'off' => [privileges switched off], 'proof', 's', 'at', 'pk' => see makeSession], or null if it isn't ours or is over. */
    private static function verifySession($token)
    {
        if (!$token || substr_count($token, '.') !== 1) return null;
        list($payload, $sig) = explode('.', $token);
        $want = self::b64(hash_hmac('sha256', 'session|' . $payload, self::$secret, true));
        if (!hash_equals($want, $sig)) return null;
        $data = json_decode((string)self::unb64($payload), true);
        if (!is_array($data) || !isset($data['e'], $data['exp']) || $data['exp'] < self::now()) return null;
        $email = self::normalEmail($data['e']);
        $off = isset($data['off']) ? $data['off'] : [];         // sessions from before 2026-12-22 have none
        if ($email === null || !is_array($off)) return null;
        $proof = isset($data['proof']) ? (int)$data['proof'] : 0;       // nor do those from before 2027-01-01 have this
        // Nor a number: what such a session is itself is its number.
        $data += ['s' => 'old-' . substr(hash('sha256', $payload), 0, 32), 'at' => isset($data['iat']) ? (int)$data['iat'] : 0, 'pk' => 0];
        return ['e' => $email, 'iat' => isset($data['iat']) ? (int)$data['iat'] : 0, 'exp' => $data['exp'], 'off' => $off, 'proof' => $proof] + self::signInOf($data);
    }

    public static function setCookie($name, $value, $maxAge)
    {
        if (self::$cfg['cookies'] !== null) {           // tests
            self::$cfg['cookies'][$name] = $value;
            return;
        }
        $_COOKIE[$name] = $value;                       // the rest of this request sees it too
        setcookie($name, $value, [
            'expires' => $maxAge > 0 ? self::now() + $maxAge : 1,
            'path' => '/',
            'secure' => (bool)self::$cfg['cookie_secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    // ------------------------------------------------------------------
    // One-time codes

    private static function codeFile($email)
    {
        return self::$cfg['state_dir'] . '/codes/' . hash('sha256', $email) . '.json';
    }

    private static function readCode($email)
    {
        $raw = @file_get_contents(self::codeFile($email));
        $rec = $raw ? json_decode($raw, true) : null;
        return is_array($rec) ? $rec + ['sent' => []] : ['sent' => []];
    }

    /** A guess that isn't counted must not be answered, so a write that fails (a full disk) is an error. */
    private static function writeCode($email, array $rec)
    {
        self::writeJson(self::codeFile($email), $rec, 'its codes');
    }

    /** All of it or nothing: written beside the file, then put in its place. */
    public static function writeJson($file, array $data, $what)
    {
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        $text = json_encode($data);
        if (@file_put_contents($tmp, $text) !== strlen($text) || !chmod($tmp, 0600) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new SiteAuthError("siteauth cannot write $what");
        }
    }

    /** $fn(the record of $email's code), one request at a time: guesses sent together are counted one by one. */
    private static function withCode($email, callable $fn)
    {
        return self::locked(self::codeFile($email), 'its codes', function () use ($email, $fn) { return $fn(self::readCode($email)); });
    }

    public static function locked($file, $what, callable $fn)
    {
        $lock = @fopen("$file.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new SiteAuthError("siteauth cannot lock $what");
        try {
            return $fn();
        } finally {
            fclose($lock);      // and unlocks it
        }
    }

    private static function codeHash($email, $code)
    {
        return hash_hmac('sha256', "code|$email|$code", self::$secret);
    }

    /**
     * Mails a code to $email if it belongs to someone with a role here.
     * Returns 'sent', 'wait' (too soon), 'failed' (not mailed), or
     * 'ignored' (no such person). The page says the same thing for all of them.
     */
    public static function sendCode($email)
    {
        $e = self::normalEmail($email);
        if ($e === null || self::accountOf($e) === null) return 'ignored';
        $code = self::newCode();
        if (!self::keepCode($e, self::codeHash($e, $code))) return 'wait';

        $site = self::$cfg['site_name'];
        $subject = "$code is your sign-in code for $site";
        $body = "Your sign-in code for $site is:\n\n    $code\n\n"
              . "It works for 10 minutes. If you didn't ask for it, ignore this email.\n";
        return self::mailTo($e, $subject, $body) ? 'sent' : 'failed';
    }

    private static function newCode() { return sprintf('%06d', random_int(0, 999999)); }

    /** Makes $hash the code that counts for $key (an address, or addKey()), within the limits; false if it's too soon. $more: kept with it. */
    private static function keepCode($key, $hash, array $more = [])
    {
        return self::withCode($key, function ($rec) use ($key, $hash, $more) {
            $now = self::now();
            $recent = array_values(array_filter($rec['sent'], function ($t) use ($now) { return $t > $now - 3600; }));
            if (($recent && max($recent) > $now - self::RESEND_AFTER) || count($recent) >= self::CODES_PER_HOUR) return false;
            $recent[] = $now;
            self::writeCode($key, $more + ['hash' => $hash, 'exp' => $now + self::CODE_TTL, 'tries' => 0, 'sent' => $recent]);
            return true;
        });
    }

    /** The record of $key's code if $code is it, which uses it up; null otherwise. */
    private static function takeCode($key, $code)
    {
        $code = preg_replace('/\D/', '', (string)$code);
        if (strlen($code) !== 6) return null;
        return self::withCode($key, function ($rec) use ($key, $code) {
            if (empty($rec['hash']) || $rec['exp'] < self::now() || $rec['tries'] >= self::CODE_TRIES) return null;
            $rec['tries']++;                            // counted before it is compared, so no guess goes uncounted
            self::writeCode($key, $rec);
            if (!hash_equals($rec['hash'], self::codeHash($key, $code))) return null;
            unset($rec['hash']);                        // a code works once
            self::writeCode($key, $rec);
            return $rec;
        });
    }

    private static function mailTo($to, $subject, $body)
    {
        $site = self::$cfg['site_name'];
        $mailer = self::$cfg['mailer'];
        if ($mailer) return (bool)$mailer($to, $subject, $body);
        $from = self::$cfg['mail_from'];
        // The web host adds no Message-ID, and Gmail refuses mail that has none.
        $id = bin2hex(random_bytes(16)) . '@' . self::$cfg['domain'];
        $headers = "From: " . self::mimeName($site) . " <$from>\r\nMessage-ID: <$id>\r\nContent-Type: text/plain; charset=UTF-8\r\nAuto-Submitted: auto-generated";
        return mail($to, self::mimeName($subject), $body, $headers);
    }

    private static function mimeName($s)
    {
        return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
    }

    /** True and signs in if $code is right; false otherwise. */
    public static function verifyCode($email, $code)
    {
        $e = self::normalEmail($email);
        if ($e === null || self::accountOf($e) === null || self::takeCode($e, $code) === null) return false;
        self::startSession($e, self::now());
        return true;
    }

    /**
     * With session_renew: the signed-in person's session starts its days again, as it is otherwise (the address,
     * what is switched off). At most once a day, since a reply that is late would put back what another request
     * changed meanwhile (a sign-out, a privilege). Called by me.php, which the badge asks on every page and no
     * cache keeps. Someone no longer in the config has no session, so nothing to renew.
     */
    public static function renewSession()
    {
        if (!self::$cfg['session_renew']) return;
        $s = self::session();
        $days = 86400 * self::$cfg['session_days'];
        if ($s === null || $s['exp'] > self::now() + $days - 86400) return;
        self::setCookie(self::sessionCookie(), self::makeSession($s['e'], $s['off'], null, $s['proof'], self::signInOf($s)), $days);
    }

    /** Signs $email in, in place of whoever this browser was signed in as. $proof, $signIn, $off: see makeSession. */
    public static function startSession($email, $proof, array $signIn = [], array $off = [])
    {
        self::endSession();
        self::setCookie(self::sessionCookie(), self::makeSession($email, $off, null, $proof, $signIn), 86400 * self::$cfg['session_days']);
        self::$user = false;
    }

    /** Ends the sign-in this browser has, in every copy of it. */
    private static function endSession()
    {
        $s = self::session();
        if (self::$why === 'unknown') throw new SiteAuthError('siteauth cannot record that a sign-in ended');
        if ($s === null) return;
        self::mark(self::$cfg['state_dir'] . '/ended', $s['s'], self::now() + 86400 * (self::$cfg['session_days'] + 1));    // no copy lasts longer
        if (self::$multi) (self::$multi)::signInEnded($s);
    }

    /** Signs out: this browser forgets the sign-in, and the server ends it, so a copy of it stops working too. */
    public static function signOut()
    {
        try {
            self::endSession();
        } finally {
            self::setCookie(self::sessionCookie(), '', 0);
            self::$user = null;
            if (self::$multi) (self::$multi)::signedOut();
        }
    }

    /** Where to go after signing in here, on the way to $next. */
    private static function afterSignIn($next) { return self::$multi ? (self::$multi)::afterSignIn($next) : $next; }

    /** auth/central.php, for multi-site login (multisite.php). */
    public static function handleCentral()
    {
        self::noStore();
        if (self::$multi) (self::$multi)::handle();
        http_response_code(404);
        self::page('Not here', '<p>There is nothing at this address. <a href="/">Back to the site</a></p>');
    }

    public static function mac($text) { return hash_hmac('sha256', $text, self::$secret); }

    // ------------------------------------------------------------------
    // Addresses a person adds to their own account (add_emails). Kept in <state_dir>/added-emails.json:
    // address => {account: its main address then, or null once it is removed, at: when that was}. One that the
    // config lists goes by the config, and one whose account isn't here any more counts for nothing until it is
    // back. A sign-in or passkey from before an address was last added or removed stays ended, whoever has it next.

    private static function addedFile() { return self::$cfg['state_dir'] . '/added-emails.json'; }

    /** A damaged file is an error: read as no list, the next address added would lose everyone's. */
    private static function readAdded()
    {
        $file = self::addedFile();
        if (!file_exists($file)) return [];
        $list = json_decode((string)@file_get_contents($file), true);
        if (!is_array($list)) throw new SiteAuthError('siteauth cannot read ' . basename($file) . ': fix it or move it away');
        foreach ($list as $e => $a) {
            if (self::normalEmail($e) !== $e || !is_array($a) || !isset($a['at']) || !array_key_exists('account', $a)
                || !is_int($a['at']) || ($a['account'] !== null && !is_string($a['account']))) {
                throw new SiteAuthError(basename($file) . ' has an entry that is not an added address');
            }
        }
        return $list;
    }

    /** Every address that signs in => its account: the config's, then those of $added it leaves free. */
    private static function withAdded(array $added)
    {
        $listed = self::$cfg['listed'];
        $of = $listed;
        foreach ($added as $e => $a) {
            if (!isset($listed[$e]) && $a['account'] !== null && isset($listed[$a['account']])) $of[$e] = $listed[$a['account']];
        }
        return $of;
    }

    /** Does something $email got at $when still count? */
    private static function holds($email, $when)
    {
        return !isset(self::$cfg['added'][$email]) || $when > self::$cfg['added'][$email]['at'];
    }

    private static function useAdded(array $added)
    {
        self::$cfg['added'] = $added;
        self::$cfg['account_of'] = self::withAdded($added);
        self::$user = false;
    }

    /** $fn(the list): the new list. One request at a time. */
    private static function changeAdded(callable $fn)
    {
        self::locked(self::addedFile(), 'the added addresses', function () use ($fn) {
            $new = $fn(self::readAdded());
            self::writeJson(self::addedFile(), $new, 'the added addresses');
            self::useAdded($new);
        });
    }

    /** The addresses that $account's person added and that sign in to it: [address => when]. */
    public static function addedEmails($account)
    {
        $out = [];
        foreach (self::$cfg['added'] as $e => $a) {
            if (!isset(self::$cfg['listed'][$e]) && self::accountOf($e) === $account) $out[$e] = $a['at'];
        }
        return $out;
    }

    /** Did a code or Google show, in the last 15 minutes, that the signed-in person reads the account's mail? */
    public static function provenRecently()
    {
        $s = self::session();
        return $s !== null && $s['proof'] > self::now() - self::PROOF_TTL;
    }

    private static function mayChangeEmails()
    {
        if (!self::$cfg['add_emails']) throw new SiteAuthError("This site doesn't let you change your addresses here.");
        $u = self::user();
        if ($u === null) throw new SiteAuthError('Sign in first.');
        if (!self::provenRecently()) throw new SiteAuthError("First show that it's you, with a code.");
        return $u['email'];
    }

    // Not an address, so it is never the same as one's sign-in code. One per account: the limits count all it asks for.
    private static function addKey($account) { return "add $account"; }

    /**
     * Mails $email a code that adds it to the signed-in person's account (confirmEmail). Returns 'sent', 'wait' or 'failed'.
     * An address that is someone else's here is told so by mail and gets no code. The person asking gets the
     * same answer as for any other, since anything else would tell who has an account here.
     */
    public static function addEmail($email)
    {
        $account = self::mayChangeEmails();
        $e = self::normalEmail($email);
        if ($e === null || strlen($e) > 254) throw new SiteAuthError('That is not an email address.');
        if (self::accountOf($e) === $account) throw new SiteAuthError("$e already signs in to your account.");
        if (count(self::addedEmails($account)) >= self::ADDED_MAX) throw new SiteAuthError('You can add ' . self::ADDED_MAX . ' addresses. Remove one first.');
        $key = self::addKey($account);
        $code = self::newCode();
        $free = self::accountOf($e) === null;
        if (!self::keepCode($key, $free ? self::codeHash($key, $code) : bin2hex(random_bytes(32)), ['email' => $e])) return 'wait';
        $site = self::$cfg['site_name'];
        $sent = $free
            ? self::mailTo($e, "$code is your code to add this address at $site",
                "Someone with an account at $site asked to add this email address to it. If that was you, type this code on the page where you asked:\n\n    $code\n\n"
                . "It works for 10 minutes. If it wasn't you, ignore this email and give the code to no one.\n")
            : self::mailTo($e, "This address already has an account at $site",
                "Someone with an account at $site asked to add this email address to it. It already signs in to an account there, so nothing was changed.\n\n"
                . "If that was you: an address can be on one account only. If it wasn't, you can ignore this email.\n");
        return $sent ? 'sent' : 'failed';
    }

    /** The address that waits for its code, or null. */
    private static function pendingEmail($account)
    {
        $rec = self::readCode(self::addKey($account));
        return !empty($rec['hash']) && $rec['exp'] >= self::now() ? $rec['email'] : null;
    }

    /** Adds the address that addEmail mailed, if $code is right; returns it, or null. The main address is told first. */
    public static function confirmEmail($code)
    {
        if (!self::$cfg['add_emails']) throw new SiteAuthError("This site doesn't let you change your addresses here.");
        $u = self::user();
        if ($u === null) throw new SiteAuthError('Sign in first.');
        $account = $u['email'];
        $rec = self::takeCode(self::addKey($account), $code);
        if ($rec === null) return null;
        $e = $rec['email'];
        self::changeAdded(function ($list) use ($e, $account) {
            self::useAdded($list);                      // as it is now, with what others added meanwhile
            if (self::accountOf($e) !== null) throw new SiteAuthError("$e already signs in to an account here.");
            if (count(self::addedEmails($account)) >= self::ADDED_MAX) throw new SiteAuthError('You can add ' . self::ADDED_MAX . ' addresses. Remove one first.');
            self::tellMain($account, "$e was added to your account", "$e was added to your account. From now on it signs in to it too.");
            $list[$e] = ['account' => $account, 'at' => self::now()];
            return $list;
        });
        return $e;
    }

    /** Takes an address the signed-in person added off their account; what it signed in to ends at once. */
    public static function removeEmail($email)
    {
        self::dropAddedEmail(self::mayChangeEmails(), $email);
    }

    /** The same for a site's own admin page. It checks no one's rights: the page must. */
    public static function dropAddedEmail($account, $email)
    {
        $e = self::normalEmail($email);
        self::changeAdded(function ($list) use ($e, $account) {
            self::useAdded($list);
            if ($e === null || !isset(self::addedEmails($account)[$e])) throw new SiteAuthError('That is not an address added to this account.');
            self::tellMain($account, "$e was removed from your account", "$e was removed from your account. It no longer signs in to it.");
            $list[$e] = ['account' => null, 'at' => self::now()];
            return $list;
        });
    }

    /** No change goes untold: if the mail can't be sent, nothing is changed. */
    private static function tellMain($account, $subject, $what)
    {
        $site = self::$cfg['site_name'];
        $url = 'https://' . self::siteHost() . self::$cfg['auth_path'] . '/';
        if (!self::mailTo($account, "$site: $subject", "$what\n\nIf this was you, there is nothing to do. If it wasn't, sign in at $url with this address, "
            . "and look at the addresses and passkeys listed there: remove any that isn't yours.\n")) {
            throw new SiteAuthError("Nothing was changed: the notice to $account could not be sent. Please try again later.");
        }
    }

    /** The address forms on the sign-in page: does what they ask and returns what to say. */
    private static function emailsForm($do)
    {
        if ($do === 'add') {
            $e = isset($_POST['address']) ? (string)$_POST['address'] : '';
            $answer = self::addEmail($e);
            if ($answer === 'wait') return 'You can ask for one code a minute and five an hour. Please wait, then ask again.';
            if ($answer === 'failed') throw new SiteAuthError('The email could not be sent. Please try again later.');
            return 'An email is on its way to ' . trim($e) . '. Type the code in it below.';
        }
        if ($do === 'confirm') {
            $e = self::confirmEmail(isset($_POST['number']) ? $_POST['number'] : '');
            return $e === null ? "That code didn't work. Check the newest email, or ask for a new code." : "$e now signs in to your account.";
        }
        if ($do === 'remove') {
            $e = isset($_POST['address']) ? (string)$_POST['address'] : '';
            self::removeEmail($e);
            return "$e no longer signs in to your account.";
        }
        throw new SiteAuthError('Unknown request.');
    }

    private static function emailSection(array $u, $csrf, $hidden)
    {
        if (!self::$cfg['add_emails']) return '';
        $account = $u['email'];
        $added = self::addedEmails($account);
        $proven = self::provenRecently();
        $rows = '';
        foreach (self::$cfg['account_of'] as $e => $of) {
            if ($of !== $account) continue;
            $rows .= '<li>' . self::h($e) . ($e === $account ? ' <span class="muted">main address</span>' : '')
                . ($proven && isset($added[$e]) ? ' <form method="post" class="inline">' . $hidden . '<input type="hidden" name="emails" value="remove"><input type="hidden" name="address" value="'
                    . self::h($e) . '"><button class="quiet">Remove</button></form>' : '') . '</li>';
        }
        $pending = self::pendingEmail($account);
        $form = $pending === null ? '' : '<form method="post">' . $hidden . '<input type="hidden" name="emails" value="confirm"><label>Code sent to ' . self::h($pending)
            . '<input name="number" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required></label><button>Add this address</button></form>';
        if ($proven) {
            $form .= '<form method="post">' . $hidden . '<input type="hidden" name="emails" value="add"><label>' . ($pending === null ? 'Add an address' : 'Or a new code, for this or another address')
                . '<input type="email" name="address" autocomplete="off" maxlength="254" required></label><button>Send it a code</button></form>';
        } else {
            $me = self::h($u['signed_in_with']);            // an ordinary sign-in again, which comes back here
            $form .= '<form method="post"><input type="hidden" name="csrf" value="' . self::h($csrf) . '"><input type="hidden" name="next" value="' . self::h(self::$cfg['auth_path']) . '/#emails">'
                . '<input type="hidden" name="email" value="' . $me . '"><p class="muted">To add or remove an address, first show that it\'s you, with a code sent to ' . $me . '.</p><button>Send me a code</button></form>';
        }
        return '<h2 id="emails">Your email addresses</h2><p class="muted">Each of these signs you in to this same account.</p><ul class="keys">' . $rows . '</ul>' . $form;
    }

    // ------------------------------------------------------------------
    // The sign-in pages (auth/index.php, auth/logout.php, auth/me.php)

    public static function csrfToken()
    {
        $t = self::cookie(self::csrfCookie());
        if (!$t || !preg_match('/^[a-f0-9]{32}$/', $t)) {
            $t = bin2hex(random_bytes(16));
            self::setCookie(self::csrfCookie(), $t, 3600);
        }
        return $t;
    }

    public static function csrfOk()
    {
        $t = self::cookie(self::csrfCookie());
        $sent = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
        return $t && hash_equals($t, $sent);
    }

    /** Only a path on this site: never another host. */
    public static function safeNext($next)
    {
        $n = (string)$next;
        if ($n === '' || $n[0] !== '/' || (strlen($n) > 1 && ($n[1] === '/' || $n[1] === '\\'))
            || preg_match('/[\x00-\x1f\\\\]/', $n)) {
            return '/';
        }
        return $n;
    }

    public static function handleLogin()
    {
        self::noStore();
        $next = self::safeNext(isset($_REQUEST['next']) ? $_REQUEST['next'] : '/');
        $csrf = self::csrfToken();
        $msg = '';
        $email = '';
        $step = 'email';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!self::csrfOk()) {
                $msg = 'That form expired. Please try again.';
            } elseif (isset($_POST['privileges']) && empty($_POST['shown'])) {     // a page from before shown[]
                $msg = 'That form expired. Please try again.';
            } elseif (isset($_POST['privileges'])) {        // the checkboxes: shown[] names them all, on[] the ticked ones
                // One this page didn't show (added since it was opened) stays as it was: nobody unticked it.
                $on = isset($_POST['on']) ? (array)$_POST['on'] : [];
                $shown = isset($_POST['shown']) ? (array)$_POST['shown'] : [];
                $off = [];
                foreach (self::heldPrivileges() as $p) {
                    if (in_array($p['key'], $shown, true) ? !in_array($p['key'], $on, true) : !$p['on']) $off[] = $p['key'];
                }
                try {
                    self::setPrivilegesOff($off);
                    header('Location: ' . $next, true, 303);
                    exit;
                } catch (SiteAuthError $e) {
                    $msg = $e->getMessage();
                }
            } elseif (isset($_POST['emails'])) {            // the account's own addresses
                try {
                    $msg = self::emailsForm($_POST['emails']);
                } catch (SiteAuthError $e) {
                    $msg = $e->getMessage();
                }
            } elseif (isset($_POST['code'])) {
                $email = (string)$_POST['email'];
                $step = 'code';
                try {
                    if (self::verifyCode($email, $_POST['code'])) {
                        header('Location: ' . self::afterSignIn($next), true, 303);
                        exit;
                    }
                    $msg = "That code didn't work. Check the newest email, or ask for a new code.";
                } catch (SiteAuthError $e) {
                    $msg = self::codesDown($e->getMessage());
                }
            } else {
                $email = (string)$_POST['email'];
                $step = 'code';
                // One answer for everyone: anything else would tell who has an account here.
                $msg = 'If that address has access here, a six-digit code is on its way to it: at most one a minute and five an hour, and only the newest works.';
                try {
                    if (self::sendCode($email) === 'failed') error_log('siteauth: the mail with a sign-in code could not be sent');
                } catch (SiteAuthError $e) {
                    $msg = self::codesDown($e->getMessage());
                }
            }
        }

        $u = self::user();
        if (self::$why === 'unknown') $msg = "This site can't check sign-ins just now, so nobody is signed in: something is wrong on its side. Please try again later.";
        $who = $u ? '<p class="who">Signed in as <b>' . self::h($u['email']) . '</b>'
            . ($u['signed_in_with'] !== $u['email'] ? ', with ' . self::h($u['signed_in_with']) : '') . ' (' . self::h(implode(', ', $u['roles']) . ' on ' . self::$cfg['domain'])
            . '). <a href="logout.php">Sign out</a></p>' : '';
        if (isset($_GET['error']) && $msg === '') {
            $errors = [
                'google' => "Google sign-in didn't finish. Please try again, or use another way.",
                'google-noaccess' => 'That Google account has no access here. Use the address you were invited with.',
                'google-unverified' => "Google hasn't verified that account's email address.",
            ];
            $msg = isset($errors[$_GET['error']]) ? $errors[$_GET['error']] : '';
        }
        if (isset($_GET['central']) && $msg === '' && self::$multi) $msg = (self::$multi)::message($_GET['central']);
        $hidden = '<input type="hidden" name="csrf" value="' . self::h($csrf) . '"><input type="hidden" name="next" value="' . self::h($next) . '">';
        $other = '';
        if ($step === 'email' && !$u) {
            $other = '<div class="ways">'
                . '<button type="button" id="sa-passkey" hidden>Sign in with a passkey</button>'
                . (self::googleReady() ? '<a class="google" href="google.php?next=' . self::h(rawurlencode($next)) . '">Sign in with Google</a>' : '')
                . '</div><p class="or">or get a code by email</p>';
        }
        $keys = $u ? self::privilegeSection($hidden) . self::emailSection($u, $csrf, $hidden) . self::passkeySection($u['email']) : '';
        if ($step === 'email') {
            $form = $other . '<form method="post">' . $hidden
                . '<label>Email<input type="email" name="email" autocomplete="email" required autofocus value="' . self::h($email) . '"></label>'
                . '<button>Send me a code</button></form>';
        } else {
            $form = '<form method="post">' . $hidden . '<input type="hidden" name="email" value="' . self::h($email) . '">'
                . '<label>Code sent to ' . self::h($email) . '<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required autofocus></label>'
                . '<button>Sign in</button></form>'
                . '<form method="post">' . $hidden . '<input type="hidden" name="email" value="' . self::h($email) . '"><button class="quiet">Send a new code</button></form>'
                . '<p><a href="?next=' . self::h(rawurlencode($next)) . '">Use another address</a></p>';
        }
        self::page($u ? 'Your sign-in' : 'Sign in', $who . ($msg ? '<p class="msg">' . self::h($msg) . '</p>' : '') . ($u && $step === 'email' ? $keys : $form)
            . '<script>' . self::passkeyJs($csrf, $next) . '</script>');
    }

    private static function codesDown($why)
    {
        error_log("siteauth: $why");
        http_response_code(500);
        return "Sign-in by code isn't working just now: something is wrong on this site's side. Please try again later.";
    }

    public static function handleLogout()
    {
        self::noStore();
        try {
            self::signOut();
        } catch (SiteAuthError $e) {
            error_log('siteauth: ' . $e->getMessage());
            http_response_code(500);
            self::page('Signed out', "<p>This browser is signed out, but the site couldn't end the sign-in on its side: something is wrong there.</p><p><a href=\"/\">Back to the site</a></p>");
            exit;
        }
        header('Location: /', true, 303);
        exit;
    }

    /**
     * auth/me.php. GET: who is signed in, or null, with site (this website) and here (the privileges it
     * uses, whoever holds them); with ?held=1 also held (this site's privileges they hold, on or off) and the csrf token a change needs. POST {"off": [privileges]} with that token in
     * X-SiteAuth-CSRF: switches off exactly those, and answers as ?held=1 does.
     */
    public static function handleMe()
    {
        self::noStore();
        header('Content-Type: application/json');
        try {
            $post = $_SERVER['REQUEST_METHOD'] === 'POST';
            if ($post) {
                $body = json_decode((string)file_get_contents('php://input'), true);
                if (!is_array($body) || !isset($body['off']) || !is_array($body['off'])) throw new SiteAuthError('Bad request.');
                self::csrfHeaderCheck();
                self::setPrivilegesOff($body['off']);
            } else self::renewSession();
            $u = self::user();
            if ($u === null && self::$multi && (self::$multi)::mayComeBack()) header('X-SiteAuth-Come-Back: 1');     // badge.js
            if ($u !== null) $u += ['site' => self::$cfg['domain'], 'here' => self::sitePrivileges()];
            if ($u !== null && ($post || isset($_GET['held']))) $u += ['held' => self::heldPrivileges(), 'csrf' => self::csrfToken()];
            echo json_encode($u);
        } catch (SiteAuthError $e) {
            http_response_code(400);
            echo json_encode(['error' => $e->getMessage()]);
        }
    }

    private static function csrfHeaderCheck()
    {
        $t = self::cookie(self::csrfCookie());
        $hdr = isset($_SERVER['HTTP_X_SITEAUTH_CSRF']) ? (string)$_SERVER['HTTP_X_SITEAUTH_CSRF'] : '';
        if (!$t || !hash_equals($t, $hdr)) throw new SiteAuthError('This page expired. Please reload it.');
    }

    /** The checkboxes on /auth/: they work without the badge or JavaScript. */
    private static function privilegeSection($hidden)
    {
        $rows = '';
        foreach (self::heldPrivileges() as $p) {
            $rows .= '<input type="hidden" name="shown[]" value="' . self::h($p['key']) . '"><label class="check"><input type="checkbox" name="on[]" value="' . self::h($p['key']) . '"' . ($p['on'] ? ' checked' : '') . '> '
                . self::h($p['description']) . '</label>';
        }
        if ($rows === '') return '';
        return '<h2 id="privileges">Your privileges on ' . self::h(self::$cfg['domain']) . '</h2><p class="muted">Untick one to use the site without it, as people who don\'t have it do. '
            . 'It changes only what you can do, in this browser, until you tick it again or sign out.</p>'
            . '<form method="post">' . $hidden . '<input type="hidden" name="privileges" value="1">' . $rows . '<button>Save</button></form>';
    }

    // ------------------------------------------------------------------
    // Passkeys (WebAuthn). A signed-in person adds one; later it signs them
    // in without a code. Kept in <state_dir>/passkeys.json, by credential id:
    // the email it proves (the address that was signed in when it was added,
    // so it works for as long as that address is on an account), its public key, its signature counter. The
    // challenge rides in a short-lived signed cookie, so nothing is pending
    // on the server. Attestation is not asked for ("none"): the site trusts
    // the key because a signed-in person added it, not because of its maker.
    // Passkeys belong to one domain, so each site has its own.

    const PASSKEY_TTL = 300;

    private static function passkeyCookie() { return self::$cfg['cookie_secure'] ? '__Host-siteauth-pk' : 'siteauth-pk'; }

    private static function rpId() { return self::siteHost(); }

    /**
     * The name this request came in on: the configured domain, or its stage copy stage.<domain>
     * (kenseehart/shared web/site-deploy). Stage keeps its own state (its docroot's parent is
     * ~/stage/<domain>), so its passkeys and its Google sign-in answer to stage.<domain>. Any other
     * name is the configured domain, except in stage's own folder, where whatever name was asked for is stage's.
     */
    public static function siteHost()
    {
        $domain = strtolower(self::$cfg['domain']);
        $host = strtolower(preg_replace('/\.?(:\d*)?$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
        return $host === 'stage.' . $domain || basename(dirname(self::homeDir())) === 'stage' ? 'stage.' . $domain : $domain;
    }

    /** Reads, or with $change rewrites under a lock, the passkey store. */
    private static function passkeys(callable $change = null)
    {
        $file = self::$cfg['state_dir'] . '/passkeys.json';
        $fh = @fopen($file, 'c+');
        if (!$fh) throw new SiteAuthError('siteauth cannot open its passkey store');
        @chmod($file, 0600);
        flock($fh, $change ? LOCK_EX : LOCK_SH);
        $raw = stream_get_contents($fh);
        $keys = $raw ? json_decode($raw, true) : [];
        if (!is_array($keys)) $keys = [];
        if ($change) {
            try {
                $keys = $change($keys);
            } catch (SiteAuthError $e) {
                flock($fh, LOCK_UN);
                fclose($fh);
                throw $e;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($keys, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            fflush($fh);
        }
        flock($fh, LOCK_UN);
        fclose($fh);
        return $keys;
    }

    /** The passkeys of the account $email signs in to, whichever of its addresses added them. */
    public static function passkeysOf($email)
    {
        $account = self::accountOf($email);
        if ($account === null) return [];
        return array_filter(self::passkeys(), function ($k) use ($account) { return self::accountOf($k['email']) === $account && self::holds($k['email'], $k['added']); });
    }

    private static function userHandle($email)
    {
        return substr(hash_hmac('sha256', "user|$email", self::$secret, true), 0, 32);
    }

    private static function challengeCookie($purpose, $email)
    {
        $c = self::b64(random_bytes(32));
        $payload = self::b64(json_encode(['p' => $purpose, 'c' => $c, 'e' => $email, 'exp' => self::now() + self::PASSKEY_TTL]));
        self::setCookie(self::passkeyCookie(), $payload . '.' . self::b64(hash_hmac('sha256', 'pk|' . $payload, self::$secret, true)), self::PASSKEY_TTL);
        return $c;
    }

    private static function takeChallenge($purpose)
    {
        $t = self::cookie(self::passkeyCookie());
        self::setCookie(self::passkeyCookie(), '', 0);         // a challenge works once
        if (!$t || substr_count($t, '.') !== 1) return null;
        list($payload, $sig) = explode('.', $t);
        if (!hash_equals(self::b64(hash_hmac('sha256', 'pk|' . $payload, self::$secret, true)), $sig)) return null;
        $d = json_decode((string)self::unb64($payload), true);
        if (!is_array($d) || $d['p'] !== $purpose || $d['exp'] < self::now()) return null;
        return $d;
    }

    /** Options for navigator.credentials.create(), for the signed-in person. */
    public static function passkeyRegisterOptions()
    {
        $u = self::user();
        if (!$u) throw new SiteAuthError('Sign in first.');
        // Multi-site login opened this: what it adds here mustn't outlast it, unless the person is shown to be here too.
        if (!empty(self::session()['m']) && !self::provenRecently()) throw new SiteAuthError('To add a passkey here, first sign out and sign in here with a code.');
        $exclude = [];
        foreach (self::passkeysOf($u['email']) as $id => $k) $exclude[] = ['type' => 'public-key', 'id' => $id];
        return [
            'challenge' => self::challengeCookie('register', $u['email']),
            'rp' => ['id' => self::rpId(), 'name' => self::$cfg['site_name']],
            'user' => ['id' => self::b64(self::userHandle($u['email'])), 'name' => $u['email'], 'displayName' => $u['email']],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -8], ['type' => 'public-key', 'alg' => -257]],
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'preferred'],
            'attestation' => 'none',
            'timeout' => self::PASSKEY_TTL * 1000,
            'excludeCredentials' => $exclude,
        ];
    }

    /** Checks a new credential from the signed-in person and stores it. Returns its id. */
    public static function passkeyRegister(array $cred, $label = '')
    {
        $u = self::user();
        $ch = self::takeChallenge('register');
        if (!$u || !$ch || $ch['e'] !== $u['email']) throw new SiteAuthError('That request expired. Please try again.');
        self::checkClientData($cred, 'webauthn.create', $ch['c']);
        $att = self::cbor((string)self::unb64((string)($cred['attestationObject'] ?? '')));
        if (!is_array($att) || !isset($att['authData'])) throw new SiteAuthError('The passkey sent something unexpected.');
        $ad = self::authData($att['authData'], true);
        $id = self::b64($ad['credId']);
        if (!isset($cred['rawId']) || !hash_equals($id, (string)$cred['rawId'])) throw new SiteAuthError('The passkey sent something unexpected.');
        $key = self::coseKey($ad['cose']);
        $email = $u['signed_in_with'];
        $now = self::now();
        $label = trim(preg_replace('/[\x00-\x1f]/', '', (string)$label));
        self::passkeys(function ($keys) use ($id, $key, $email, $ad, $label, $now) {
            if (isset($keys[$id])) throw new SiteAuthError('That passkey is already added.');
            $keys[$id] = $key + ['email' => $email, 'count' => $ad['count'], 'added' => $now,
                                 'label' => substr($label !== '' ? $label : 'Passkey', 0, 60), 'used' => null];
            return $keys;
        });
        return $id;
    }

    /** Options for navigator.credentials.get(): any passkey saved for this site. */
    public static function passkeyLoginOptions()
    {
        return ['challenge' => self::challengeCookie('login', ''), 'rpId' => self::rpId(),
                'userVerification' => 'preferred', 'timeout' => self::PASSKEY_TTL * 1000, 'allowCredentials' => []];
    }

    /** Checks an assertion; signs in and returns the account's main address, or throws. */
    public static function passkeyLogin(array $cred)
    {
        $ch = self::takeChallenge('login');
        if (!$ch) throw new SiteAuthError('That request expired. Please try again.');
        $client = self::checkClientData($cred, 'webauthn.get', $ch['c']);
        $id = (string)($cred['rawId'] ?? '');
        $keys = self::passkeys();
        if ($id === '' || !isset($keys[$id])) throw new SiteAuthError('This passkey is not set up on this site. Sign in with a code, then add it.');
        $k = $keys[$id];
        $authData = (string)self::unb64((string)($cred['authenticatorData'] ?? ''));
        $ad = self::authData($authData, false);
        $sig = (string)self::unb64((string)($cred['signature'] ?? ''));
        if (!self::verifySig($k, $authData . hash('sha256', $client, true), $sig)) throw new SiteAuthError('The passkey could not be checked.');
        if (($k['count'] > 0 || $ad['count'] > 0) && $ad['count'] <= $k['count']) throw new SiteAuthError('This passkey looks copied, so it was refused.');
        $email = $k['email'];
        $account = self::accountOf($email);
        if ($account === null || !self::holds($email, $k['added'])) throw new SiteAuthError('That address has no access here now.');
        $now = self::now();
        self::passkeys(function ($keys) use ($id, $ad, $now) {
            if (isset($keys[$id])) { $keys[$id]['count'] = $ad['count']; $keys[$id]['used'] = $now; }
            return $keys;
        });
        self::startSession($email, 0, ['pk' => $now]);         // a passkey doesn't show who reads the mail now
        return $account;
    }

    public static function passkeyRemove($id)
    {
        $u = self::user();
        if (!$u) throw new SiteAuthError('Sign in first.');
        $account = $u['email'];
        self::passkeys(function ($keys) use ($id, $account) {
            if (isset($keys[$id]) && self::accountOf($keys[$id]['email']) === $account) unset($keys[$id]);
            return $keys;
        });
    }

    /** JSON endpoint for the sign-in page's script: auth/passkey.php. */
    public static function handlePasskey()
    {
        self::noStore();
        header('Content-Type: application/json');
        try {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new SiteAuthError('POST only');
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body)) throw new SiteAuthError('Bad request.');
            self::csrfHeaderCheck();
            echo json_encode(self::passkeyOp($body));
        } catch (SiteAuthError $e) {
            http_response_code(400);
            echo json_encode(['error' => $e->getMessage()]);
        }
    }

    public static function passkeyOp(array $body)
    {
        $op = (string)($body['op'] ?? '');
        if ($op === 'register-options') return self::passkeyRegisterOptions();
        if ($op === 'register') return ['id' => self::passkeyRegister((array)($body['credential'] ?? []), (string)($body['label'] ?? ''))];
        if ($op === 'login-options') return self::passkeyLoginOptions();
        if ($op === 'login') return ['email' => self::passkeyLogin((array)($body['credential'] ?? [])), 'next' => self::afterSignIn(self::safeNext($body['next'] ?? '/'))];
        if ($op === 'remove') { self::passkeyRemove((string)($body['id'] ?? '')); return ['ok' => true]; }
        throw new SiteAuthError('Unknown request.');
    }

    private static function checkClientData(array $cred, $type, $challenge)
    {
        $raw = (string)self::unb64((string)($cred['clientDataJSON'] ?? ''));
        $c = json_decode($raw, true);
        if (!is_array($c) || ($c['type'] ?? '') !== $type) throw new SiteAuthError('The passkey sent something unexpected.');
        if (!hash_equals($challenge, (string)($c['challenge'] ?? ''))) throw new SiteAuthError('That request expired. Please try again.');
        $o = parse_url((string)($c['origin'] ?? ''));
        $host = strtolower($o['host'] ?? '');
        $scheme = $o['scheme'] ?? '';
        $rp = self::rpId();
        if (($scheme !== 'https' && self::$cfg['cookie_secure']) || ($host !== $rp && substr($host, -strlen($rp) - 1) !== '.' . $rp)
            || !empty($c['crossOrigin'])) {
            throw new SiteAuthError('That passkey request came from another site.');
        }
        return $raw;
    }

    private static function authData($d, $withKey)
    {
        if (strlen($d) < 37) throw new SiteAuthError('The passkey sent something unexpected.');
        if (!hash_equals(hash('sha256', self::rpId(), true), substr($d, 0, 32))) throw new SiteAuthError('That passkey is for another site.');
        $flags = ord($d[32]);
        if (!($flags & 0x01)) throw new SiteAuthError('The passkey was used without anyone present.');
        $out = ['flags' => $flags, 'count' => unpack('N', substr($d, 33, 4))[1]];
        if ($withKey) {
            if (!($flags & 0x40) || strlen($d) < 55) throw new SiteAuthError('The passkey sent no key.');
            $len = unpack('n', substr($d, 53, 2))[1];
            $out['credId'] = substr($d, 55, $len);
            $pos = 55 + $len;
            $out['cose'] = self::cbor($d, $pos);
            if (strlen($out['credId']) !== $len || $len === 0 || !is_array($out['cose'])) throw new SiteAuthError('The passkey sent something unexpected.');
        }
        return $out;
    }

    /** COSE public key => ['alg', 'pem'] (ES256, RS256) or ['alg', 'raw'] (Ed25519). */
    private static function coseKey(array $k)
    {
        $kty = $k[1] ?? null;
        $alg = $k[3] ?? null;
        if ($kty === 2 && $alg === -7 && ($k[-1] ?? null) === 1 && strlen($k[-2] ?? '') === 32 && strlen($k[-3] ?? '') === 32) {
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $k[-2] . $k[-3];
            return ['alg' => -7, 'pem' => self::pem($der)];
        }
        if ($kty === 3 && $alg === -257 && strlen($k[-1] ?? '') >= 256 && ($k[-2] ?? '') !== '') {
            $int = function ($b) { $b = ltrim($b, "\0"); if (ord($b[0]) & 0x80) $b = "\0" . $b; return "\x02" . self::derLen(strlen($b)) . $b; };
            $rsa = $int($k[-1]) . $int($k[-2]);
            $rsa = "\x30" . self::derLen(strlen($rsa)) . $rsa;
            $bits = "\x03" . self::derLen(strlen($rsa) + 1) . "\0" . $rsa;
            $algId = hex2bin('300d06092a864886f70d0101010500');
            $der = "\x30" . self::derLen(strlen($algId) + strlen($bits)) . $algId . $bits;
            return ['alg' => -257, 'pem' => self::pem($der)];
        }
        if ($kty === 1 && $alg === -8 && ($k[-1] ?? null) === 6 && strlen($k[-2] ?? '') === 32) {
            return ['alg' => -8, 'raw' => self::b64($k[-2])];
        }
        throw new SiteAuthError('This kind of passkey is not supported here.');
    }

    private static function derLen($n)
    {
        if ($n < 128) return chr($n);
        $b = ltrim(pack('N', $n), "\0");
        return chr(0x80 | strlen($b)) . $b;
    }

    private static function pem($der)
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function verifySig(array $k, $data, $sig)
    {
        if ($sig === '') return false;
        if ($k['alg'] === -8) {
            return function_exists('sodium_crypto_sign_verify_detached') && strlen($sig) === 64
                && sodium_crypto_sign_verify_detached($sig, $data, (string)self::unb64($k['raw']));
        }
        $pub = openssl_pkey_get_public($k['pem']);
        return $pub !== false && openssl_verify($data, $sig, $pub, OPENSSL_ALGO_SHA256) === 1;
    }

    /** A small CBOR reader: enough for WebAuthn (ints, strings, arrays, maps). */
    private static function cbor($s, &$pos = 0)
    {
        if ($pos >= strlen($s)) throw new SiteAuthError('The passkey sent something unexpected.');
        $b = ord($s[$pos++]);
        $major = $b >> 5;
        $info = $b & 0x1f;
        if ($major === 7) {
            if ($info === 20) return false;
            if ($info === 21) return true;
            if ($info === 22 || $info === 23) return null;
            throw new SiteAuthError('The passkey sent something unexpected.');
        }
        if ($info < 24) $n = $info;
        elseif ($info === 24) $n = ord($s[$pos++]);
        elseif ($info === 25) { $n = unpack('n', substr($s, $pos, 2))[1]; $pos += 2; }
        elseif ($info === 26) { $n = unpack('N', substr($s, $pos, 4))[1]; $pos += 4; }
        elseif ($info === 27) { $n = unpack('J', substr($s, $pos, 8))[1]; $pos += 8; }
        else throw new SiteAuthError('The passkey sent something unexpected.');
        switch ($major) {
            case 0: return $n;
            case 1: return -1 - $n;
            case 2: case 3:
                if ($n < 0 || $pos + $n > strlen($s)) throw new SiteAuthError('The passkey sent something unexpected.');
                $v = substr($s, $pos, $n); $pos += $n; return $v;
            case 4:
                if ($n > 1000) throw new SiteAuthError('The passkey sent something unexpected.');
                $a = []; for ($i = 0; $i < $n; $i++) $a[] = self::cbor($s, $pos); return $a;
            case 5:
                if ($n > 1000) throw new SiteAuthError('The passkey sent something unexpected.');
                $m = []; for ($i = 0; $i < $n; $i++) { $key = self::cbor($s, $pos); if (!is_int($key) && !is_string($key)) throw new SiteAuthError('The passkey sent something unexpected.'); $m[$key] = self::cbor($s, $pos); } return $m;
            case 6: return self::cbor($s, $pos);                   // a tag: take the value
        }
        throw new SiteAuthError('The passkey sent something unexpected.');
    }

    private static function passkeySection($email)
    {
        $rows = '';
        foreach (self::passkeysOf($email) as $id => $k) {
            $rows .= '<li>' . self::h($k['label']) . ' <span class="muted">added ' . gmdate('M j, Y', $k['added'])
                . ($k['used'] ? ', last used ' . gmdate('M j, Y', $k['used']) : '') . '</span> '
                . '<button type="button" class="quiet sa-remove" data-id="' . self::h($id) . '">Remove</button></li>';
        }
        return '<h2>Passkeys</h2><p class="muted">A passkey signs you in here with your fingerprint, face or device PIN, with no emailed code. Each site keeps its own.</p>'
            . ($rows ? '<ul class="keys">' . $rows . '</ul>' : '<p class="muted" id="sa-none">You have no passkey on this site yet.</p>')
            . '<button type="button" id="sa-add" hidden>Add a passkey</button><p class="msg" id="sa-msg"></p>'
            . '<p><a href="/">Back to the site</a></p>';
    }

    /** A button that asks for a passkey and then opens $next, for a page of multisite.php. */
    public static function passkeyButton($label, $next)
    {
        return '<div class="ways"><button type="button" id="sa-passkey" hidden>' . self::h($label) . '</button></div><script>' . self::passkeyJs(self::csrfToken(), $next) . '</script>';
    }

    private static function passkeyJs($csrf, $next)
    {
        return 'var SA_CSRF=' . json_encode($csrf) . ',SA_NEXT=' . json_encode($next) . ';' . <<<'JS'
(function(){
var $=function(i){return document.getElementById(i)};
var b64=function(buf){var s='',a=new Uint8Array(buf);for(var i=0;i<a.length;i++)s+=String.fromCharCode(a[i]);return btoa(s).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'')};
var unb64=function(s){s=s.replace(/-/g,'+').replace(/_/g,'/');while(s.length%4)s+='=';var b=atob(s),a=new Uint8Array(b.length);for(var i=0;i<b.length;i++)a[i]=b.charCodeAt(i);return a.buffer};
var call=function(op,extra){var body=Object.assign({op:op},extra||{});return fetch('passkey.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-SiteAuth-CSRF':SA_CSRF},body:JSON.stringify(body)}).then(function(r){return r.json().then(function(j){if(!r.ok)throw new Error(j.error||'Something went wrong.');return j})})};
var say=function(t){var m=$('sa-msg');if(!m){m=document.createElement('p');m.className='msg';m.id='sa-msg';var w=document.querySelector('.ways');w.parentNode.insertBefore(m,w)}m.textContent=t};
if(!window.PublicKeyCredential||!navigator.credentials)return;
var login=$('sa-passkey');
if(login){login.hidden=false;login.onclick=function(){call('login-options').then(function(o){o.challenge=unb64(o.challenge);return navigator.credentials.get({publicKey:o})}).then(function(c){return call('login',{next:SA_NEXT,credential:{rawId:b64(c.rawId),clientDataJSON:b64(c.response.clientDataJSON),authenticatorData:b64(c.response.authenticatorData),signature:b64(c.response.signature)}})}).then(function(r){location.href=r.next}).catch(function(e){say(e.name==='NotAllowedError'?'Passkey sign-in was cancelled.':e.message)})}}
var add=$('sa-add');
if(add){add.hidden=false;add.onclick=function(){call('register-options').then(function(o){o.challenge=unb64(o.challenge);o.user.id=unb64(o.user.id);o.excludeCredentials=o.excludeCredentials.map(function(x){return{type:x.type,id:unb64(x.id)}});return navigator.credentials.create({publicKey:o})}).then(function(c){var ua=(navigator.userAgentData&&navigator.userAgentData.platform)||navigator.platform||'';return call('register',{label:'Passkey'+(ua?' on '+ua:''),credential:{rawId:b64(c.rawId),clientDataJSON:b64(c.response.clientDataJSON),attestationObject:b64(c.response.attestationObject)}})}).then(function(){location.reload()}).catch(function(e){say(e.name==='NotAllowedError'||e.name==='InvalidStateError'?'No passkey was added.':e.message)})}}
document.querySelectorAll('.sa-remove').forEach(function(b){b.onclick=function(){if(!confirm('Remove this passkey from this site?'))return;call('remove',{id:b.dataset.id}).then(function(){location.reload()}).catch(function(e){say(e.message)})}});
})();
JS;
    }

    // ------------------------------------------------------------------
    // Sign in with Google (OpenID Connect, authorization code flow). The ID
    // token comes straight from Google's token endpoint over TLS, which OIDC
    // allows in place of checking its signature; its issuer, audience,
    // expiry and nonce are still checked, and the email must be verified.

    private static function oidcCookie() { return self::$cfg['cookie_secure'] ? '__Host-siteauth-oidc' : 'siteauth-oidc'; }

    /** @var string */
    private static $lastNext = '/';

    public static function googleReady()
    {
        $g = self::$cfg['google'];
        return !empty($g['client_id']) && !empty($g['client_secret']);
    }

    public static function googleRedirectUri()
    {
        return 'https://' . self::rpId() . self::$cfg['auth_path'] . '/google.php';
    }

    /** The URL that starts a Google sign-in (and sets its state cookie). */
    public static function googleStart($next)
    {
        $state = self::b64(random_bytes(24));
        $nonce = self::b64(random_bytes(24));
        $payload = self::b64(json_encode(['s' => $state, 'n' => $nonce, 'next' => self::safeNext($next), 'exp' => self::now() + 600]));
        self::setCookie(self::oidcCookie(), $payload . '.' . self::b64(hash_hmac('sha256', 'oidc|' . $payload, self::$secret, true)), 600);
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => self::$cfg['google']['client_id'], 'redirect_uri' => self::googleRedirectUri(),
            'response_type' => 'code', 'scope' => 'openid email', 'state' => $state, 'nonce' => $nonce,
            'prompt' => 'select_account',
        ]);
    }

    /** auth/google.php: starts the Google sign-in, or finishes it. */
    public static function handleGoogle()
    {
        self::noStore();
        if (!self::googleReady()) self::googleBack('google');
        if (!isset($_GET['code']) && !isset($_GET['error'])) {
            header('Location: ' . self::googleStart(isset($_GET['next']) ? $_GET['next'] : '/'), true, 303);
            exit;
        }
        $r = self::googleFinish($_GET);
        if ($r !== 'ok') self::googleBack($r);
        header('Location: ' . self::afterSignIn(self::$lastNext), true, 303);
        exit;
    }

    private static function googleBack($err)
    {
        header('Location: ' . self::$cfg['auth_path'] . '/?error=' . rawurlencode($err), true, 303);
        exit;
    }

    /** Checks Google's answer and signs in: 'ok', or 'google', 'google-unverified', 'google-noaccess'. */
    public static function googleFinish(array $q)
    {
        $t = self::cookie(self::oidcCookie());
        self::setCookie(self::oidcCookie(), '', 0);
        if (!$t || substr_count($t, '.') !== 1 || empty($q['code']) || empty($q['state'])) return 'google';
        list($payload, $sig) = explode('.', $t);
        if (!hash_equals(self::b64(hash_hmac('sha256', 'oidc|' . $payload, self::$secret, true)), $sig)) return 'google';
        $d = json_decode((string)self::unb64($payload), true);
        if (!is_array($d) || $d['exp'] < self::now() || !hash_equals($d['s'], (string)$q['state'])) return 'google';
        self::$lastNext = self::safeNext($d['next']);
        $g = self::$cfg['google'];
        $resp = self::httpPost('https://oauth2.googleapis.com/token', [
            'code' => (string)$q['code'], 'client_id' => $g['client_id'], 'client_secret' => $g['client_secret'],
            'redirect_uri' => self::googleRedirectUri(), 'grant_type' => 'authorization_code',
        ]);
        $tok = $resp ? json_decode($resp, true) : null;
        if (!is_array($tok) || empty($tok['id_token']) || substr_count($tok['id_token'], '.') !== 2) return 'google';
        $claims = json_decode((string)self::unb64(explode('.', $tok['id_token'])[1]), true);
        if (!is_array($claims)) return 'google';
        $aud = (array)($claims['aud'] ?? []);
        if (!in_array($claims['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)
            || !in_array($g['client_id'], $aud, true) || ($claims['exp'] ?? 0) < self::now()
            || !hash_equals($d['n'], (string)($claims['nonce'] ?? ''))) return 'google';
        $verified = $claims['email_verified'] ?? false;
        if ($verified !== true && $verified !== 'true') return 'google-unverified';
        $email = self::normalEmail($claims['email'] ?? '');
        if ($email === null || self::accountOf($email) === null) return 'google-noaccess';
        self::startSession($email, self::now());
        return 'ok';
    }

    private static function httpPost($url, array $form)
    {
        if (self::$cfg['http_post']) return (self::$cfg['http_post'])($url, $form);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true]);
        $out = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($out !== false && $code === 200) ? $out : null;
    }

    // ------------------------------------------------------------------
    // Serving protected files kept outside the web root

    const TYPES = [
        'html' => 'text/html; charset=utf-8', 'json' => 'application/json', 'js' => 'text/javascript',
        'css' => 'text/css', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml',
        'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'm4a' => 'audio/mp4',
        'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
    ];

    /** Resolves $rel under $root, refusing anything that leaves it. */
    public static function resolve($root, $rel)
    {
        $base = realpath($root);
        if ($base === false) return null;
        $rel = ltrim(str_replace('\\', '/', rawurldecode($rel)), '/');
        if ($rel === '' || strpos($rel, "\0") !== false) return null;
        foreach (explode('/', $rel) as $part) {
            if ($part === '..' || ($part !== '' && $part[0] === '.')) return null;   // no dotfiles, no climbing
        }
        $path = realpath($base . '/' . $rel);
        if ($path === false || !is_file($path) || strpos($path, $base . '/') !== 0) return null;
        return $path;
    }

    /** Sends a file with Range support (audio seeking), then exits. */
    public static function sendFile($path)
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $type = isset(self::TYPES[$ext]) ? self::TYPES[$ext] : 'application/octet-stream';
        $size = filesize($path);
        $mtime = filemtime($path);
        $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
        header('Content-Type: ' . $type);
        header('Cache-Control: private, no-cache');
        header('X-Content-Type-Options: nosniff');
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
        header('Accept-Ranges: bytes');
        if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
            http_response_code(304);
            exit;
        }
        $start = 0;
        $end = $size - 1;
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'], $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
            else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
            if ($start > $end || $start >= $size) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                exit;
            }
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        $len = $end - $start + 1;
        header('Content-Length: ' . $len);
        if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
        $fh = fopen($path, 'rb');
        fseek($fh, $start);
        while ($len > 0 && !feof($fh)) {
            $chunk = fread($fh, min(65536, $len));
            echo $chunk;
            $len -= strlen($chunk);
            flush();
        }
        fclose($fh);
        exit;
    }

    // ------------------------------------------------------------------
    // Small page shell

    public static function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

    private static function noStore()
    {
        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header('X-Frame-Options: DENY');
            header('Referrer-Policy: same-origin');
        }
    }

    public static function page($title, $bodyHtml)
    {
        $site = self::h(self::$cfg['site_name']);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . self::h($title) . " · $site</title><style>"
            . ':root{--bg:#fbf8f1;--fg:#2b2620;--muted:#6f665a;--accent:#8a5a14;--line:#e3dccd}'
            . '@media (prefers-color-scheme:dark){:root{--bg:#1d1a16;--fg:#ede6da;--muted:#a99f90;--accent:#e0b062;--line:#3a342c}}'
            . 'body{margin:0;background:var(--bg);color:var(--fg);font:17px/1.5 Georgia,serif}'
            . 'main{max-width:26rem;margin:12vh auto;padding:0 16px}h1{font-weight:normal;margin:0 0 .2rem}'
            . '.site{color:var(--muted);margin:0 0 1.5rem}label{display:block;margin:1rem 0}'
            . 'input{display:block;width:100%;box-sizing:border-box;margin-top:.3rem;padding:.6rem;font:inherit;border:1px solid var(--line);border-radius:6px;background:transparent;color:inherit}'
            . 'label.check{display:flex;gap:.6rem;align-items:baseline;margin:.5rem 0}label.check input{display:inline-block;width:auto;flex:none;margin:0}'
            . 'button{font:inherit;padding:.55rem 1.1rem;border-radius:6px;border:0;background:var(--accent);color:var(--bg);cursor:pointer;margin:.3rem 0}'
            . 'button.quiet{background:transparent;color:var(--accent);padding-left:0}a{color:var(--accent)}.msg,.who,.muted{color:var(--muted)}'
            . 'h2{font-weight:normal;font-size:1.2rem;margin:1.8rem 0 .3rem}.keys{padding-left:1.1rem}.keys li{margin:.4rem 0;overflow-wrap:anywhere}form.inline{display:inline}'
            . '.ways{display:flex;flex-direction:column;gap:.5rem;margin:1rem 0}.ways button,.ways a.google{display:block;text-align:center;width:100%;box-sizing:border-box}'
            . 'a.google{padding:.55rem 1.1rem;border-radius:6px;border:1px solid var(--line);text-decoration:none;color:var(--fg)}'
            . '.or{color:var(--muted);text-align:center;font-size:.9rem;margin:1.2rem 0 0}'
            . "</style></head><body><main><h1>" . self::h($title) . "</h1><p class=\"site\"><a href=\"/\">$site</a></p>$bodyHtml</main></body></html>";
    }
}
