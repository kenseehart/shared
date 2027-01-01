<?php
// A software passkey (P-256, Ed25519, RSA) for the tests.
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
    function get($challenge, $origin = 'https://example.org', $bump = 1, $rp = 'example.org') {
        $this->count += $bump;
        $cd = json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => $origin]);
        $ad = hash('sha256', $rp, true) . chr(0x05) . pack('N', $this->count);
        return ['rawId' => b64u($this->credId), 'clientDataJSON' => b64u($cd), 'authenticatorData' => b64u($ad),
                'signature' => b64u($this->sign($ad . hash('sha256', $cd, true)))];
    }
}
