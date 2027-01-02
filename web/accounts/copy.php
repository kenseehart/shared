<?php
/**
 * php copy.php <the folder that holds .siteauth> <domain> [more files in that folder...]
 *
 * For a backup: writes one JSON object to its output with a copy of the site's accounts file, made by SQLite itself, and
 * the sign-in's own lists beside it (passkeys, which hold public keys only, and the addresses people added):
 *   {"made": when, "files": {name: {"sha256": ..., "base64": ...}}, "absent": [names that aren't there]}
 * No signing key, no codes. Exit code 1 and a line on the error output if anything can't be read; then nothing is written.
 * Meant to be the one command of an ssh key (restrict, command="php .../copy.php ...").
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/accounts.php';

$tmp = null;
$code = 0;
try {
    if ($argc < 3) throw new AccountsError('usage: copy.php <folder> <domain> [files]');
    $state = ".siteauth/$argv[2]";
    $names = array_merge(["$state/passkeys.json", "$state/added-emails.json"], array_slice($argv, 3));
    $tmp = tempnam(sys_get_temp_dir(), 'accounts-copy-');         // private: 0600
    if (!$tmp) throw new AccountsError('no room for the copy');
    Accounts::copy("$argv[1]/$state/accounts.db", $tmp);
    $out = ['made' => gmdate('c'), 'files' => [], 'absent' => []];
    foreach (["$state/accounts.db" => $tmp] + array_combine($names, array_map(function ($n) use ($argv) { return "$argv[1]/$n"; }, $names)) as $name => $path) {
        if (!file_exists($path)) { $out['absent'][] = $name; continue; }
        $text = is_file($path) ? @file_get_contents($path) : false;
        if ($text === false) throw new AccountsError("$name cannot be read");
        $out['files'][$name] = ['sha256' => hash('sha256', $text), 'base64' => base64_encode($text)];
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'accounts copy: ' . $e->getMessage() . "\n");
    $code = 1;
}
if ($tmp) @unlink($tmp);      // it holds everyone's addresses
exit($code);
