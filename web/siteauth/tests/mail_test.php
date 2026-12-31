<?php
// php web/siteauth/tests/mail_test.php  (exit code 0 = all passed)
// The mail with a code as PHP hands it to the server's sendmail (here a script that keeps it): its headers.
$dir = sys_get_temp_dir() . '/siteauth-mail-' . bin2hex(random_bytes(4));
if (!isset($argv[1])) {         // sendmail_path can only be set when PHP starts
    mkdir($dir, 0700);
    file_put_contents("$dir/sendmail", "#!/bin/sh\ncat >> " . escapeshellarg("$dir/mail") . "\n");
    chmod("$dir/sendmail", 0700);
    passthru(escapeshellarg(PHP_BINARY) . ' -d sendmail_path=' . escapeshellarg("$dir/sendmail") . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($dir), $code);
    exec('rm -rf ' . escapeshellarg($dir));
    exit($code);
}
$dir = $argv[1];
require __DIR__ . '/../siteauth.php';
require __DIR__ . '/model.php';

$failures = 0;
function check($cond, $what) { global $failures; echo ($cond ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$cond) $failures++; }

SiteAuth::boot(['site_name' => 'Test Site', 'domain' => 'example.org', 'users' => [], 'sysadmins' => ['ken@example.org', 'ana@example.org'],
    'state_dir' => "$dir/state", 'roles_file' => testModel($dir), 'cookies' => []]);
check(SiteAuth::sendCode('ken@example.org') === 'sent' && SiteAuth::sendCode('ana@example.org') === 'sent', 'two codes are mailed');
$mail = str_replace("\r\n", "\n", file_get_contents("$dir/mail"));
check(preg_match_all('/^Message-ID: <([0-9a-f]{32}@example\.org)>$/mi', $mail, $m) === 2 && $m[1][0] !== $m[1][1], 'each has a Message-ID of its own (Gmail refuses mail without one)');
check(preg_match('/^From: Test Site <no-reply@example\.org>$/m', $mail) === 1, 'and says who it is from');
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
