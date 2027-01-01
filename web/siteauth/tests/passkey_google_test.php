<?php
// php web/siteauth/tests/passkey_google_test.php  (exit code 0 = all passed)
// Passkeys against a software authenticator made here (P-256, Ed25519, RSA),
// and Sign in with Google against a stubbed token endpoint.
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) {
    global $failures;
    echo ($cond ? "ok   " : "FAIL ") . $what . "\n";
    if (!$cond) $failures++;
}
function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function unb64u($s) { return base64_decode(strtr($s, '-_', '+/')); }
function cborHead($major, $n) {
    if ($n < 24) return chr(($major << 5) | $n);
    if ($n < 256) return chr(($major << 5) | 24) . chr($n);
    if ($n < 65536) return chr(($major << 5) | 25) . pack('n', $n);
    return chr(($major << 5) | 26) . pack('N', $n);
}
// values: int, ['b', bytes], string (text), array (map when assoc via ['m', [[k, v], ...]])
function cbor($v) {
    if (is_int($v)) return $v >= 0 ? cborHead(0, $v) : cborHead(1, -1 - $v);
    if (is_string($v)) return cborHead(3, strlen($v)) . $v;
    if ($v[0] === 'b') return cborHead(2, strlen($v[1])) . $v[1];
    if ($v[0] === 'm') { $o = cborHead(5, count($v[1])); foreach ($v[1] as $kv) $o .= cbor($kv[0]) . cbor($kv[1]); return $o; }
    throw new Exception('bad cbor value');
}

/** A software authenticator for one key type. */
final class Authenticator {
    public $alg, $credId, $count = 0, $priv, $cose;
    function __construct($alg) {
        $this->alg = $alg;
        $this->credId = random_bytes(16);
        if ($alg === -7) {
            $this->priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $d = openssl_pkey_get_details($this->priv)['ec'];
            $this->cose = ['m', [[1, 2], [3, -7], [-1, 1], [-2, ['b', str_pad($d['x'], 32, "\0", STR_PAD_LEFT)]], [-3, ['b', str_pad($d['y'], 32, "\0", STR_PAD_LEFT)]]]];
        } elseif ($alg === -257) {
            $this->priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $d = openssl_pkey_get_details($this->priv)['rsa'];
            $this->cose = ['m', [[1, 3], [3, -257], [-1, ['b', $d['n']]], [-2, ['b', $d['e']]]]];
        } else {
            $this->priv = sodium_crypto_sign_keypair();
            $this->cose = ['m', [[1, 1], [3, -8], [-1, 6], [-2, ['b', sodium_crypto_sign_publickey($this->priv)]]]];
        }
    }
    function sign($data) {
        if ($this->alg === -8) return sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($this->priv));
        openssl_sign($data, $sig, $this->priv, OPENSSL_ALGO_SHA256);
        return $sig;
    }
    function create($challenge, $rp = 'example.org', $origin = 'https://example.org') {
        $cd = json_encode(['type' => 'webauthn.create', 'challenge' => $challenge, 'origin' => $origin]);
        $ad = hash('sha256', $rp, true) . chr(0x45) . pack('N', $this->count) . str_repeat("\0", 16)
            . pack('n', strlen($this->credId)) . $this->credId . cbor($this->cose);
        $att = cbor(['m', [['fmt', 'none'], ['attStmt', ['m', []]], ['authData', ['b', $ad]]]]);
        return ['rawId' => b64u($this->credId), 'clientDataJSON' => b64u($cd), 'attestationObject' => b64u($att)];
    }
    function get($challenge, $origin = 'https://example.org', $bump = 1) {
        $this->count += $bump;
        $cd = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin]);
        $ad = hash('sha256', 'example.org', true) . chr(0x05) . pack('N', $this->count);
        return ['rawId' => b64u($this->credId), 'clientDataJSON' => b64u($cd), 'authenticatorData' => b64u($ad),
                'signature' => b64u($this->sign($ad . hash('sha256', $cd, true)))];
    }
}

$state = sys_get_temp_dir() . '/siteauth-pk-test-' . bin2hex(random_bytes(4));
$clock = 1000000;
$mail = [];
$http = null;
$config = [
    'site_name' => 'Test Site', 'domain' => 'example.org',
    'users' => ['singer@example.org' => 'music', 'dev@example.org' => 'webdev'],
    'state_dir' => $state,
    'roles_file' => testModel($state),
    'mailer' => function ($to, $s, $b) use (&$mail) { $mail[] = $b; return true; },
    'now' => function () use (&$clock) { return $clock; },
    'cookies' => [],
    'google' => [],
];
$signIn = function ($email) use (&$mail, &$clock) {
    $clock += 120;
    SiteAuth::sendCode($email);
    preg_match('/(\d{6})/', end($mail), $m);
    return SiteAuth::verifyCode($email, $m[1]);
};
$fails = function ($f) { try { $f(); return false; } catch (SiteAuthError $e) { return true; } };

SiteAuth::boot($config);
check($fails(function () { SiteAuth::passkeyOp(['op' => 'register-options']); }), 'no passkey can be added while signed out');

foreach ([-7 => 'P-256', -8 => 'Ed25519', -257 => 'RSA'] as $alg => $name) {
    SiteAuth::boot($config);
    check($signIn('singer@example.org'), "$name: signed in with a code");
    $a = new Authenticator($alg);
    $o = SiteAuth::passkeyOp(['op' => 'register-options']);
    check($o['rp']['id'] === 'example.org' && $o['user']['name'] === 'singer@example.org', "$name: register options name the site and person");
    $r = SiteAuth::passkeyOp(['op' => 'register', 'credential' => $a->create($o['challenge']), 'label' => 'Test key']);
    check($r['id'] === b64u($a->credId), "$name: passkey added");
    SiteAuth::signOut();
    check(SiteAuth::user() === null, "$name: signed out");
    $o = SiteAuth::passkeyOp(['op' => 'login-options']);
    $got = SiteAuth::passkeyOp(['op' => 'login', 'credential' => $a->get($o['challenge'])]);
    check($got['email'] === 'singer@example.org' && SiteAuth::user()['email'] === 'singer@example.org', "$name: signed in with the passkey");
    SiteAuth::signOut();
}

// Refusals, with the P-256 key.
SiteAuth::boot($config);
$signIn('dev@example.org');
$a = new Authenticator(-7);
$o = SiteAuth::passkeyOp(['op' => 'register-options']);
check($fails(function () use ($a, $o) { SiteAuth::passkeyOp(['op' => 'register', 'credential' => $a->create($o['challenge'], 'evil.example')]); }), 'a key for another site is refused');
$o = SiteAuth::passkeyOp(['op' => 'register-options']);
check($fails(function () use ($a, $o) { SiteAuth::passkeyOp(['op' => 'register', 'credential' => $a->create($o['challenge'], 'example.org', 'https://evil.example')]); }), 'a request from another origin is refused');
$o = SiteAuth::passkeyOp(['op' => 'register-options']);
SiteAuth::passkeyOp(['op' => 'register', 'credential' => $a->create($o['challenge'])]);
check(count(SiteAuth::passkeysOf('dev@example.org')) === 1, 'dev has one passkey');
SiteAuth::signOut();

$o = SiteAuth::passkeyOp(['op' => 'login-options']);
$cred = $a->get($o['challenge']);
SiteAuth::passkeyOp(['op' => 'login', 'credential' => $cred]);
SiteAuth::signOut();
check($fails(function () use ($cred) { SiteAuth::passkeyOp(['op' => 'login', 'credential' => $cred]); }), 'a used challenge does not work twice');
$o = SiteAuth::passkeyOp(['op' => 'login-options']);
check($fails(function () use ($a, $o) { SiteAuth::passkeyOp(['op' => 'login', 'credential' => $a->get($o['challenge'], 'https://example.org', 0)]); }), 'a counter that did not move is refused');
$o = SiteAuth::passkeyOp(['op' => 'login-options']);
$bad = $a->get($o['challenge']);
$bad['signature'] = b64u(str_repeat("\x30", 70));
check($fails(function () use ($bad) { SiteAuth::passkeyOp(['op' => 'login', 'credential' => $bad]); }), 'a bad signature is refused');
$o = SiteAuth::passkeyOp(['op' => 'login-options']);
check($fails(function () use ($o) { SiteAuth::passkeyOp(['op' => 'login', 'credential' => (new Authenticator(-7))->get($o['challenge'])]); }), 'an unknown passkey is refused');
$clock += 1000;
check($fails(function () use ($a, $o) { SiteAuth::passkeyOp(['op' => 'login', 'credential' => $a->get($o['challenge'])]); }), 'an expired challenge is refused');
check(SiteAuth::user() === null, 'nobody signed in after the refusals');

// Someone removed from the config can't use their passkey.
$cfg2 = $config;
unset($cfg2['users']['dev@example.org']);
SiteAuth::boot($cfg2);
$o = SiteAuth::passkeyOp(['op' => 'login-options']);
check($fails(function () use ($a, $o) { SiteAuth::passkeyOp(['op' => 'login', 'credential' => $a->get($o['challenge'])]); }), 'a removed person cannot sign in with their passkey');

// Removing a passkey.
SiteAuth::boot($config);
$signIn('dev@example.org');
SiteAuth::passkeyOp(['op' => 'remove', 'id' => b64u($a->credId)]);
check(count(SiteAuth::passkeysOf('dev@example.org')) === 0, 'a passkey can be removed by its owner');
check((fileperms("$state/passkeys.json") & 0077) === 0, 'passkey store is private');

// Google.
check(!SiteAuth::googleReady(), 'no Google button without a client');
$config['google'] = ['client_id' => 'cid.apps.googleusercontent.com', 'client_secret' => 'shh'];
$token = function ($claims) { return json_encode(['id_token' => 'x.' . b64u(json_encode($claims)) . '.sig']); };
$config['http_post'] = function ($url, $form) use (&$http) { return $http ? $http($url, $form) : null; };
$googleSignIn = function ($claimsFor, $stateOverride = null) use (&$config, &$http, $token) {
    SiteAuth::boot($config);
    SiteAuth::signOut();
    $url = SiteAuth::googleStart('/hinarios/');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);
    $seen = null;
    $http = function ($u, $form) use ($claimsFor, $q, $token, &$seen) { $seen = $form; return $token($claimsFor($q)); };
    $r = SiteAuth::googleFinish(['code' => 'abc', 'state' => $stateOverride ?: $q['state']]);
    return [$r, $q, $seen];
};
SiteAuth::boot($config);
check(SiteAuth::googleReady(), 'Google button once the client is set');
$good = function ($q) use (&$clock) { return ['iss' => 'https://accounts.google.com', 'aud' => 'cid.apps.googleusercontent.com', 'exp' => $clock + 300,
    'nonce' => $q['nonce'], 'email' => 'Singer@example.org', 'email_verified' => true]; };
list($r, $q, $seen) = $googleSignIn($good);
check($q['redirect_uri'] === 'https://example.org/auth/google.php' && $q['scope'] === 'openid email', 'Google is asked for openid email, back to /auth/google.php');
check($r === 'ok' && SiteAuth::user()['email'] === 'singer@example.org' && $seen['redirect_uri'] === 'https://example.org/auth/google.php', 'signed in with Google');
list($r) = $googleSignIn($good, 'forged');
check($r === 'google' && SiteAuth::user() === null, 'a wrong state is refused');
list($r) = $googleSignIn(function ($q) use ($good) { return ['nonce' => 'other'] + $good($q); });
check($r === 'google' && SiteAuth::user() === null, 'a wrong nonce is refused');
list($r) = $googleSignIn(function ($q) use ($good) { return ['aud' => 'someone-else'] + $good($q); });
check($r === 'google', 'a token for another client is refused');
list($r) = $googleSignIn(function ($q) use ($good) { return ['email_verified' => false] + $good($q); });
check($r === 'google-unverified', 'an unverified Google email is refused');
list($r) = $googleSignIn(function ($q) use ($good) { return ['email' => 'stranger@gmail.com'] + $good($q); });
check($r === 'google-noaccess' && SiteAuth::user() === null, 'a Google account with no role here is refused');

list($r) = $googleSignIn(function ($q) use ($good) { return ['email' => 'Singer@home.example'] + $good($q); });
check($r === 'google-noaccess', 'nor one whose address is on no account');

// One account, two addresses (more_emails): Google and passkeys, whichever address they prove.
$plain = $config;
$config['more_emails'] = ['singer@example.org' => ['singer@home.example']];
list($r) = $googleSignIn(function ($q) use ($good) { return ['email' => 'Singer@home.example'] + $good($q); });
check($r === 'ok' && SiteAuth::user()['email'] === 'singer@example.org', 'Google with the second address signs in to the account');
$had = array_keys(SiteAuth::passkeysOf('singer@example.org'));
check(count($had) === 3 && array_keys(SiteAuth::passkeysOf('singer@home.example')) === $had, 'its passkeys are the account\'s, seen from either address');
$b = new Authenticator(-7);
$o = SiteAuth::passkeyOp(['op' => 'register-options']);
check($o['user']['name'] === 'singer@example.org' && array_column($o['excludeCredentials'], 'id') === $had, 'a new passkey is for the account, and skips the ones it has');
SiteAuth::passkeyOp(['op' => 'register', 'credential' => $b->create($o['challenge'])]);
SiteAuth::signOut();
$use = function ($cfg) use ($b) {
    SiteAuth::boot($cfg);
    $o = SiteAuth::passkeyOp(['op' => 'login-options']);
    return SiteAuth::passkeyOp(['op' => 'login', 'credential' => $b->get($o['challenge'])])['email'];
};
check($use($config) === 'singer@example.org' && SiteAuth::user()['email'] === 'singer@example.org', 'a passkey added from the second address signs in to the account');
check($fails(function () use ($use, $plain) { $use($plain); }), 'and stops when that address is taken off it');
check(count(SiteAuth::passkeysOf('singer@example.org')) === 3 && SiteAuth::passkeysOf('singer@home.example') === [], 'the account keeps its own');
// A passkey someone added under an address before it was linked goes with the address.
$own = ['users' => ['singer@home.example' => 'music'] + $plain['users']] + $plain;
check($use($own) === 'singer@home.example' && $use($config) === 'singer@example.org', 'a passkey from before the linking signs in to the account the address is on now');
SiteAuth::boot(['cookies' => ['__Host-siteauth' => SiteAuth::makeSession('dev@example.org')]] + $config);
SiteAuth::passkeyOp(['op' => 'remove', 'id' => b64u($b->credId)]);
check(count(SiteAuth::passkeysOf('singer@example.org')) === 4, 'nobody else can remove it');
SiteAuth::boot(['cookies' => ['__Host-siteauth' => SiteAuth::makeSession('singer@example.org')]] + $config);
SiteAuth::passkeyOp(['op' => 'remove', 'id' => b64u($b->credId)]);
check(array_keys(SiteAuth::passkeysOf('singer@example.org')) === $had, 'the person can, from any of their addresses');
$config = $plain;

// The same with an address the person added (add_emails). Google shows they read the mail; a passkey does not.
$config['add_emails'] = true;
$mailed = function () use (&$mail) { preg_match('/(\d{6})/', end($mail), $m); return $m[1]; };
SiteAuth::boot($config);
$signIn('singer@example.org');
$a = new Authenticator(-7);
SiteAuth::passkeyOp(['op' => 'register', 'credential' => $a->create(SiteAuth::passkeyOp(['op' => 'register-options'])['challenge'])]);
SiteAuth::signOut();
SiteAuth::passkeyOp(['op' => 'login', 'credential' => $a->get(SiteAuth::passkeyOp(['op' => 'login-options'])['challenge'])]);
check(SiteAuth::user() !== null && !SiteAuth::provenRecently() && $fails(function () { SiteAuth::addEmail('new@home.example'); }), 'a passkey sign-in alone adds no address');
list($r) = $googleSignIn($good);
check($r === 'ok' && SiteAuth::provenRecently() && SiteAuth::addEmail('new@home.example') === 'sent' && SiteAuth::confirmEmail($mailed()) === 'new@home.example', 'a Google sign-in is enough');
$clock += 120;
$signIn('new@home.example');
$n = new Authenticator(-7);
SiteAuth::passkeyOp(['op' => 'register', 'credential' => $n->create(SiteAuth::passkeyOp(['op' => 'register-options'])['challenge'])]);
$b = $n;
$use = function ($cfg) use ($b) {
    SiteAuth::boot($cfg);
    return SiteAuth::passkeyOp(['op' => 'login', 'credential' => $b->get(SiteAuth::passkeyOp(['op' => 'login-options'])['challenge'])])['email'];
};
$clock += 120;
check($use($config) === 'singer@example.org' && count(SiteAuth::passkeysOf('singer@example.org')) === 5, 'a passkey made with the added address signs in to the account');
$signIn('singer@example.org');
SiteAuth::removeEmail('new@home.example');
check($fails(function () use ($use, $config) { $use($config); }) && count(SiteAuth::passkeysOf('singer@example.org')) === 4, 'and ends with it');
$relisted = ['add_emails' => true, 'users' => ['new@home.example' => 'music'] + $plain['users']] + $plain;
check($fails(function () use ($use, $relisted) { $use($relisted); }), 'also when the address gets an account of its own');
$clock += 3600;
SiteAuth::boot($config); $signIn('singer@example.org');
SiteAuth::addEmail('new@home.example'); SiteAuth::confirmEmail($mailed());
check(SiteAuth::accountOf('new@home.example') === 'singer@example.org' && $fails(function () use ($use, $config) { $use($config); }), 'also when the address is added again');
unset($config['add_emails']);

// Stage (stage.<domain>, its own state): Google and passkeys answer to the stage name; any other
// name is the configured domain.
$_SERVER['HTTP_HOST'] = 'stage.example.org';
check(SiteAuth::siteHost() === 'stage.example.org', 'on stage, the site host is stage.<domain>');
list($r, $q) = $googleSignIn($good);
check($q['redirect_uri'] === 'https://stage.example.org/auth/google.php', 'on stage, Google comes back to stage');
$_SERVER['HTTP_HOST'] = 'evil.example.net';
check(SiteAuth::siteHost() === 'example.org', 'another host name is the configured domain');
$_SERVER['HTTP_HOST'] = 'stage.example.org:443';
check(SiteAuth::siteHost() === 'stage.example.org', 'a port is ignored');
unset($_SERVER['HTTP_HOST']);
check(SiteAuth::siteHost() === 'example.org', 'no host: the configured domain');

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);
