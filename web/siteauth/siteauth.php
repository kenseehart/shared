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
 * Sign-in is a six-digit code mailed to the person's address: no passwords
 * to keep or leak. The session is a cookie signed with a key that lives
 * outside the web root; roles are looked up on every request, so removing
 * someone from the config takes effect at once.
 *
 * Roles and privileges come from roles.json (the shared role model).
 * PHP 7.4 or later, no extensions beyond the standard build.
 */

final class SiteAuthError extends RuntimeException {}

final class SiteAuth
{
    const CODE_TTL = 600;          // a code is good for 10 minutes
    const CODE_TRIES = 5;          // wrong guesses before a code is void
    const RESEND_AFTER = 60;       // seconds between codes to one address
    const CODES_PER_HOUR = 5;

    /** @var array */
    private static $cfg = null;
    /** @var array */
    private static $model = null;
    /** @var string */
    private static $secret = null;
    /** @var array|null|false  false = not looked up yet */
    private static $user = false;

    // ------------------------------------------------------------------
    // Setup

    /**
     * $config keys:
     *   site_name   "Center for the Holy Light"
     *   domain      "centerfortheholylight.org"
     *   users       [email => role or [roles]] for this site
     *   sysadmins   [email, ...]: every privilege (optional)
     *   state_dir   where the signing key and pending codes live; must be
     *               outside the web root (default: ~/.siteauth/<domain>)
     *   roles_file  default: roles.json next to this file
     *   auth_path   URL of the sign-in pages (default "/auth")
     *   mail_from   default "no-reply@<domain>"
     *   session_days default 30
     *   mailer      optional callable($to, $subject, $body): bool (tests)
     *   now         optional callable(): int (tests)
     *   cookies     optional array to read cookies from (tests)
     *   cookie_secure false only for a local http test server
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
            'state_dir' => $home . '/.siteauth/' . $domain,
            'roles_file' => __DIR__ . '/roles.json',
            'auth_path' => '/auth',
            'mail_from' => 'no-reply@' . $domain,
            'session_days' => 30,
            'mailer' => null,
            'now' => null,
            'cookies' => null,
            'cookie_secure' => true,
        ];
        self::$cfg = $config;
        self::$model = self::loadModel($config['roles_file']);
        self::$cfg['people'] = self::people($config['users'], $config['sysadmins']);
        self::$secret = self::loadSecret($config['state_dir']);
        self::$user = false;
    }

    private static function homeDir()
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
        $m += ['aliases' => []];
        foreach ($m['roles'] as $role => $privs) {
            foreach ($privs as $p) {
                if ($p !== '*' && !isset($m['privileges'][$p])) {
                    throw new SiteAuthError("role $role names the unknown privilege $p");
                }
            }
        }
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

    /** email => [roles], sysadmins merged in. */
    private static function people(array $users, array $sysadmins)
    {
        $out = [];
        foreach ($users as $email => $roles) {
            $e = self::normalEmail($email);
            if ($e === null) throw new SiteAuthError("not an email address: $email");
            foreach ((array)$roles as $r) $out[$e][] = self::canonicalRole($r);
        }
        foreach ($sysadmins as $email) {
            $e = self::normalEmail($email);
            if ($e === null) throw new SiteAuthError("not an email address: $email");
            $out[$e][] = 'sysadmin';
        }
        foreach ($out as $e => $rs) $out[$e] = array_values(array_unique($rs));
        return $out;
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
        if (!is_dir("$dir/codes")) @mkdir("$dir/codes", 0700);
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

    private static function now()
    {
        $f = self::$cfg['now'];
        return $f ? (int)$f() : time();
    }

    private static function cookie($name)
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

    /** ['email', 'roles', 'privileges'] or null. */
    public static function user()
    {
        if (self::$user !== false) return self::$user;
        self::$user = null;
        $email = self::verifySession(self::cookie(self::sessionCookie()));
        if ($email !== null && isset(self::$cfg['people'][$email])) {
            $roles = self::$cfg['people'][$email];
            self::$user = ['email' => $email, 'roles' => $roles, 'privileges' => self::privilegesOf($roles)];
        }
        return self::$user;
    }

    public static function can($privilege)
    {
        if (!isset(self::$model['privileges'][$privilege])) {
            throw new SiteAuthError("unknown privilege $privilege");
        }
        $u = self::user();
        return $u !== null && in_array($privilege, $u['privileges'], true);
    }

    /** Gate a page: sends to sign-in, or answers 403, and exits. */
    public static function requirePrivilege($privilege)
    {
        if (self::can($privilege)) return self::user();
        self::noStore();
        if (self::user() === null) {
            $next = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
            header('Location: ' . self::$cfg['auth_path'] . '/?next=' . rawurlencode(self::safeNext($next)), true, 302);
            exit;
        }
        http_response_code(403);
        $u = self::user();
        self::page('Not available', '<p>You are signed in as <b>' . self::h($u['email']) . '</b>, but this page needs the <b>'
            . self::h($privilege) . '</b> privilege. Ask a sysadmin to add it.</p>'
            . '<p><a href="' . self::h(self::$cfg['auth_path']) . '/logout.php">Sign out</a></p>');
        exit;
    }

    // ------------------------------------------------------------------
    // Session cookie: base64url(json) . "." . base64url(hmac)

    private static function b64($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function unb64($s) { return base64_decode(strtr($s, '-_', '+/'), true); }

    public static function makeSession($email)
    {
        $now = self::now();
        $payload = self::b64(json_encode(['e' => $email, 'iat' => $now, 'exp' => $now + 86400 * self::$cfg['session_days']]));
        return $payload . '.' . self::b64(hash_hmac('sha256', 'session|' . $payload, self::$secret, true));
    }

    private static function verifySession($token)
    {
        if (!$token || substr_count($token, '.') !== 1) return null;
        list($payload, $sig) = explode('.', $token);
        $want = self::b64(hash_hmac('sha256', 'session|' . $payload, self::$secret, true));
        if (!hash_equals($want, $sig)) return null;
        $data = json_decode((string)self::unb64($payload), true);
        if (!is_array($data) || !isset($data['e'], $data['exp']) || $data['exp'] < self::now()) return null;
        return self::normalEmail($data['e']);
    }

    private static function setCookie($name, $value, $maxAge)
    {
        if (self::$cfg['cookies'] !== null) {           // tests
            self::$cfg['cookies'][$name] = $value;
            return;
        }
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

    private static function writeCode($email, array $rec)
    {
        $file = self::codeFile($email);
        $tmp = $file . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($rec), LOCK_EX);
        @chmod($tmp, 0600);
        rename($tmp, $file);
    }

    private static function codeHash($email, $code)
    {
        return hash_hmac('sha256', "code|$email|$code", self::$secret);
    }

    /**
     * Mails a code to $email if it belongs to someone with a role here.
     * Returns 'sent', 'wait' (too soon), or 'ignored' (no such person:
     * the page says the same thing either way).
     */
    public static function sendCode($email)
    {
        $e = self::normalEmail($email);
        if ($e === null || !isset(self::$cfg['people'][$e])) return 'ignored';
        $now = self::now();
        $rec = self::readCode($e);
        $recent = array_values(array_filter($rec['sent'], function ($t) use ($now) { return $t > $now - 3600; }));
        if (($recent && max($recent) > $now - self::RESEND_AFTER) || count($recent) >= self::CODES_PER_HOUR) return 'wait';

        $code = sprintf('%06d', random_int(0, 999999));
        $recent[] = $now;
        self::writeCode($e, ['hash' => self::codeHash($e, $code), 'exp' => $now + self::CODE_TTL, 'tries' => 0, 'sent' => $recent]);

        $site = self::$cfg['site_name'];
        $subject = "$code is your sign-in code for $site";
        $body = "Your sign-in code for $site is:\n\n    $code\n\n"
              . "It works for 10 minutes. If you didn't ask for it, ignore this email.\n";
        $mailer = self::$cfg['mailer'];
        if ($mailer) return $mailer($e, $subject, $body) ? 'sent' : 'failed';
        $from = self::$cfg['mail_from'];
        $headers = "From: " . self::mimeName($site) . " <$from>\r\nContent-Type: text/plain; charset=UTF-8\r\nAuto-Submitted: auto-generated";
        return mail($e, self::mimeName($subject), $body, $headers) ? 'sent' : 'failed';
    }

    private static function mimeName($s)
    {
        return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
    }

    /** True and signs in if $code is right; false otherwise. */
    public static function verifyCode($email, $code)
    {
        $e = self::normalEmail($email);
        $code = preg_replace('/\D/', '', (string)$code);
        if ($e === null || strlen($code) !== 6 || !isset(self::$cfg['people'][$e])) return false;
        $rec = self::readCode($e);
        if (empty($rec['hash']) || $rec['exp'] < self::now() || $rec['tries'] >= self::CODE_TRIES) return false;
        if (!hash_equals($rec['hash'], self::codeHash($e, $code))) {
            $rec['tries']++;
            self::writeCode($e, $rec);
            return false;
        }
        unset($rec['hash']);                            // a code works once
        self::writeCode($e, $rec);
        self::setCookie(self::sessionCookie(), self::makeSession($e), 86400 * self::$cfg['session_days']);
        self::$user = false;
        return true;
    }

    public static function signOut()
    {
        self::setCookie(self::sessionCookie(), '', 0);
        self::$user = null;
    }

    // ------------------------------------------------------------------
    // The sign-in pages (auth/index.php, auth/logout.php, auth/me.php)

    private static function csrfToken()
    {
        $t = self::cookie(self::csrfCookie());
        if (!$t || !preg_match('/^[a-f0-9]{32}$/', $t)) {
            $t = bin2hex(random_bytes(16));
            self::setCookie(self::csrfCookie(), $t, 3600);
        }
        return $t;
    }

    private static function csrfOk()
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
            } elseif (isset($_POST['code'])) {
                $email = (string)$_POST['email'];
                if (self::verifyCode($email, $_POST['code'])) {
                    header('Location: ' . $next, true, 303);
                    exit;
                }
                $step = 'code';
                $msg = "That code didn't work. Check the newest email, or ask for a new code.";
            } else {
                $email = (string)$_POST['email'];
                $r = self::sendCode($email);
                $step = 'code';
                $msg = $r === 'wait' ? 'A code was sent a moment ago. Check your inbox, or wait a minute and ask again.'
                     : ($r === 'failed' ? "The code couldn't be sent just now. Please try again in a few minutes."
                     : 'If that address has access here, a six-digit code is on its way to it.');
            }
        }

        $u = self::user();
        $who = $u ? '<p class="who">Signed in as <b>' . self::h($u['email']) . '</b> (' . self::h(implode(', ', $u['roles']))
            . '). <a href="logout.php">Sign out</a></p>' : '';
        $hidden = '<input type="hidden" name="csrf" value="' . self::h($csrf) . '"><input type="hidden" name="next" value="' . self::h($next) . '">';
        if ($step === 'email') {
            $form = '<form method="post">' . $hidden
                . '<label>Email<input type="email" name="email" autocomplete="email" required autofocus value="' . self::h($email) . '"></label>'
                . '<button>Send me a code</button></form>';
        } else {
            $form = '<form method="post">' . $hidden . '<input type="hidden" name="email" value="' . self::h($email) . '">'
                . '<label>Code sent to ' . self::h($email) . '<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" required autofocus></label>'
                . '<button>Sign in</button></form>'
                . '<form method="post">' . $hidden . '<input type="hidden" name="email" value="' . self::h($email) . '"><button class="quiet">Send a new code</button></form>'
                . '<p><a href="?next=' . self::h(rawurlencode($next)) . '">Use another address</a></p>';
        }
        self::page('Sign in', $who . ($msg ? '<p class="msg">' . self::h($msg) . '</p>' : '') . $form);
    }

    public static function handleLogout()
    {
        self::noStore();
        self::signOut();
        header('Location: /', true, 303);
        exit;
    }

    public static function handleMe()
    {
        self::noStore();
        header('Content-Type: application/json');
        echo json_encode(self::user());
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
            . 'button{font:inherit;padding:.55rem 1.1rem;border-radius:6px;border:0;background:var(--accent);color:var(--bg);cursor:pointer;margin:.3rem 0}'
            . 'button.quiet{background:transparent;color:var(--accent);padding-left:0}a{color:var(--accent)}.msg,.who{color:var(--muted)}'
            . "</style></head><body><main><h1>" . self::h($title) . "</h1><p class=\"site\"><a href=\"/\">$site</a></p>$bodyHtml</main></body></html>";
    }
}
