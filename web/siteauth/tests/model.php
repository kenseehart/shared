<?php
// The shared role model for the tests' made-up site, example.org: the real roles.json, with
// example.org using every privilege (or only $here). $change edits the model first.
function testModel($dir, array $here = null, callable $change = null)
{
    $m = json_decode(file_get_contents(__DIR__ . '/../roles.json'), true);
    $m['sites']['example.org'] = $here !== null ? $here : array_keys($m['privileges']);
    if ($change) $m = $change($m);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $file = $dir . '/roles-' . bin2hex(random_bytes(4)) . '.json';
    file_put_contents($file, json_encode($m));
    return $file;
}
