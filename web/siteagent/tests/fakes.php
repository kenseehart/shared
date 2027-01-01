<?php
// For site_test.php: GitHub as one JSON file, and a Claude that turns the h1 into what it is asked to say.
final class FakeGitHub
{
    private $file;
    private $d;
    function __construct($file) { $this->file = $file; $this->load(); }
    private function load() { $this->d = is_file($this->file) ? json_decode(file_get_contents($this->file), true) : null; }
    private function save() { file_put_contents($this->file, json_encode($this->d)); }
    function start(array $files) { $c = str_repeat('0', 40); $this->d = ['head' => $c, 'commits' => [$c => $files], 'trees' => [], 'tags' => []]; $this->save(); }
    function head() { $this->load(); return $this->d['head']; }
    function tags() { $this->load(); return $this->d['tags']; }
    static function sha($s) { return sha1('blob ' . strlen($s) . "\0" . $s); }
    private function text($sha) { foreach ($this->d['commits'] as $files) foreach ($files as $t) if (self::sha($t) === $sha) return $t; throw new Exception("no blob $sha"); }

    function __invoke($method, $url, $body)
    {
        $this->load();
        $path = "$method " . substr($url, strlen('/repos/owner/repo'));
        $blobs = function ($files, $strip) { $o = []; foreach ($files as $p => $t) if (strpos($p, $strip) === 0) $o[] = ['path' => substr($p, strlen($strip)), 'type' => 'blob', 'sha' => self::sha($t), 'size' => strlen($t)]; return $o; };
        if ($path === 'GET /git/ref/heads/main') return [200, ['object' => ['sha' => $this->d['head']]]];
        if (preg_match('#^GET /git/commits/(\w+)$#', $path, $m)) return [200, ['tree' => ['sha' => $m[1]]]];
        if (preg_match('#^GET /git/trees/(\w+)$#', $path, $m)) return [200, ['tree' => [['path' => 'site', 'type' => 'tree', 'sha' => "site-$m[1]"]]]];
        if (preg_match('#^GET /git/trees/site-(\w+)\?recursive=1$#', $path, $m)) return [200, ['tree' => $blobs($this->d['commits'][$m[1]], 'site/')]];
        if (preg_match('#^GET /git/blobs/(\w+)$#', $path, $m)) return [200, ['content' => base64_encode($this->text($m[1]))]];
        if (preg_match('#^GET /compare/(\w+)\.\.\.(\w+)$#', $path, $m)) { $o = array_keys($this->d['commits']); return [200, ['status' => array_search($m[1], $o) <= array_search($m[2], $o) ? 'ahead' : 'behind']]; }
        if (strpos($path, 'GET /git/matching-refs/') === 0) { $o = []; foreach ($this->d['tags'] as $r => $c) if (strpos($r, 'refs/' . substr($path, 23)) === 0) $o[] = ['ref' => $r, 'object' => ['type' => 'commit', 'sha' => $c]]; return [200, $o]; }
        if ($path === 'POST /git/trees') {
            $files = $this->d['commits'][$body['base_tree']];
            foreach ($body['tree'] as $e) if (array_key_exists('sha', $e)) { if ($e['sha'] === null) unset($files[$e['path']]); else $files[$e['path']] = $this->text($e['sha']); } else $files[$e['path']] = $e['content'];
            $this->d['trees'][$id = sha1(json_encode($files) . count($this->d['trees']))] = $files;
            $this->save();
            return [201, ['sha' => $id]];
        }
        if ($path === 'POST /git/commits') { $this->d['commits'][$id = sha1(json_encode($body) . count($this->d['commits']))] = $this->d['trees'][$body['tree']]; $this->save(); return [201, ['sha' => $id]]; }
        if ($path === 'PATCH /git/refs/heads/main') { $this->d['head'] = $body['sha']; $this->save(); return [200, []]; }
        if ($path === 'POST /git/refs') { if (isset($this->d['tags'][$body['ref']])) return [422, []]; $this->d['tags'][$body['ref']] = $body['sha']; $this->save(); return [201, []]; }
        return [404, null];
    }
}

function fakeClaude()
{
    $answer = function ($request) {
        $m = json_decode((string)$request->getBody(), true)['messages'];
        $last = end($m)['content'];
        $content = [['type' => 'text', 'text' => 'The heading says it now.']];
        $stop = 'end_turn';
        if (is_string($last)) {
            $content = [['type' => 'tool_use', 'id' => 't' . count($m), 'name' => 'str_replace_based_edit_tool',
                         'input' => ['command' => 'create', 'path' => '/index.html', 'file_text' => '<h1>' . preg_replace('/^Say /', '', $last) . '</h1>']]];
            $stop = 'tool_use';
        }
        return GuzzleHttp\Promise\Create::promiseFor(new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'stop_reason' => $stop, 'stop_sequence' => null, 'content' => $content, 'usage' => ['input_tokens' => 1000, 'output_tokens' => 100]])));
    };
    return new Anthropic\Client(apiKey: 'test', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $answer])]);
}
