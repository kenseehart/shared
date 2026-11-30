<?php
// php web/siteagent/tests/siteagent_test.php  (after composer install in web/siteagent; exit 0 = all passed)
// No network: Claude is a queue of canned replies, GitHub is an in-memory repo.
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../SiteAgent.php';

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

$failures = 0;
function check($cond, $what) {
    global $failures;
    echo ($cond ? "ok   " : "FAIL ") . $what . "\n";
    if (!$cond) $failures++;
}

// ---- A tiny GitHub: commits -> {path => text}, blobs and trees by sha.
class FakeRepo {
    public $files = [];   // repo path => text at head
    public $head = 'c0';
    public $commits = [];
    public $calls = [];
    private $n = 0;
    function __construct($files) { $this->files = $files; $this->commits['c0'] = $files; }
    static function sha($s) { return sha1($s); }
    function treeFor($files, $prefix) {
        // the tree object for directory $prefix ('' = root), named by content
        $entries = [];
        foreach ($files as $p => $t) {
            if ($prefix !== '' && strpos($p, "$prefix/") !== 0) continue;
            $rest = $prefix === '' ? $p : substr($p, strlen($prefix) + 1);
            $seg = explode('/', $rest)[0];
            $entries[$seg] = strpos($rest, '/') === false ? ['type' => 'blob', 'sha' => self::sha($t), 'size' => strlen($t)] : ['type' => 'tree'];
        }
        return $entries;
    }
    function __invoke($method, $url, $body) {
        $this->calls[] = "$method $url";
        $path = preg_replace('#^/repos/owner/repo#', '', $url);
        if ($method === 'GET' && $path === '/git/ref/heads/main') return [200, ['object' => ['sha' => $this->head]]];
        if ($method === 'GET' && preg_match('#^/git/commits/(\w+)$#', $path, $m)) return [200, ['tree' => ['sha' => "T:{$m[1]}:"]]];
        if ($method === 'GET' && preg_match('#^/git/trees/T:(\w+):([^?]*)(\?recursive=1)?$#', $path, $m)) {
            $files = $this->commits[$m[1]];
            $dir = $m[2];
            if (!empty($m[3])) {
                $out = [];
                foreach ($files as $p => $t) {
                    if (strpos($p, "$dir/") === 0) $out[] = ['path' => substr($p, strlen($dir) + 1), 'type' => 'blob', 'sha' => self::sha($t), 'size' => strlen($t)];
                }
                return [200, ['tree' => $out]];
            }
            $out = [];
            foreach ($this->treeFor($files, $dir) as $seg => $e) {
                $out[] = ['path' => $seg, 'type' => $e['type'], 'sha' => $e['type'] === 'tree' ? "T:{$m[1]}:" . ($dir === '' ? $seg : "$dir/$seg") : $e['sha']];
            }
            return [200, ['tree' => $out]];
        }
        if ($method === 'GET' && preg_match('#^/git/blobs/(\w+)$#', $path, $m)) {
            foreach ($this->commits as $files) foreach ($files as $t) if (self::sha($t) === $m[1]) return [200, ['content' => chunk_split(base64_encode($t), 60, "\n")]];
            return [404, null];
        }
        if ($method === 'POST' && $path === '/git/trees') {
            preg_match('#^T:(\w+):$#', $body['base_tree'], $m);
            $files = $this->commits[$m[1]];
            foreach ($body['tree'] as $e) {
                if (array_key_exists('sha', $e) && $e['sha'] === null) unset($files[$e['path']]);
                else $files[$e['path']] = $e['content'];
            }
            $id = 'n' . (++$this->n);
            $this->pending[$id] = $files;
            return [201, ['sha' => $id]];
        }
        if ($method === 'POST' && $path === '/git/commits') {
            $id = 'c' . (++$this->n);
            $this->commits[$id] = $this->pending[$body['tree']];
            $this->messages[$id] = $body;
            return [201, ['sha' => $id]];
        }
        if ($method === 'PATCH' && $path === '/git/refs/heads/main') {
            $this->head = $body['sha'];
            $this->files = $this->commits[$body['sha']];
            return [200, []];
        }
        return [404, null];
    }
    public $pending = [];
    public $messages = [];
    // Someone else pushes a change.
    function push($path, $text) {
        $id = 'c' . (++$this->n);
        $this->commits[$id] = $this->files;
        $this->commits[$id][$path] = $text;
        $this->files = $this->commits[$id];
        $this->head = $id;
    }
}

function reply($stop, array $content) {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_' . bin2hex(random_bytes(3)), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'stop_reason' => $stop, 'stop_sequence' => null, 'content' => $content, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    ]));
}
function edit($id, array $input) { return ['type' => 'tool_use', 'id' => $id, 'name' => 'str_replace_based_edit_tool', 'input' => $input]; }

$sent = [];
function agent($repo, array $replies, &$sent, $email = 'ken@example.org', $state = null) {
    static $dir;
    $dir = $state ?: ($dir ?: sys_get_temp_dir() . '/siteagent-test-' . bin2hex(random_bytes(4)));
    $stack = HandlerStack::create(new MockHandler($replies));
    $stack->push(Middleware::history($sent));
    $client = new Anthropic\Client(apiKey: 'test', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack])]);
    return new SiteAgent([
        'site_name' => 'Test Church', 'domain' => 'example.org', 'repo' => 'owner/repo', 'site_dir' => 'church.org/site',
        'email' => $email, 'state_dir' => $dir, 'secrets' => ['anthropic_api_key' => 'k', 'github_token' => 't'],
        'client' => $client, 'github' => $repo,
    ]);
}
function run(SiteAgent $a, $max = 10) { for ($i = 0; $i < $max; $i++) { $v = $a->step(); if ($v['done']) return $v; } return $v; }

$repo = new FakeRepo([
    'church.org/site/index.html' => "<h1>Hello</h1>\n<p>Old text</p>\n",
    'church.org/site/style.css' => "body{}\n",
    'church.org/site/auth/config.php' => "<?php secret",
    'church.org/CLAUDE.md' => "notes",
]);

// ---- A turn that lists, edits and publishes.
$a = agent($repo, [
    reply('tool_use', [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'], ['type' => 'text', 'text' => 'Let me look.'], edit('t1', ['command' => 'view', 'path' => '/'])]),
    reply('tool_use', [edit('t2', ['command' => 'str_replace', 'path' => '/index.html', 'old_str' => 'Old text', 'new_str' => 'New text'])]),
    reply('end_turn', [['type' => 'text', 'text' => 'I changed the paragraph.']]),
], $sent);
check($a->ready(), 'ready with both secrets');
$a->send('Change the paragraph to say New text');
$v = run($a);
check($v['done'] && !$v['busy'], 'turn finishes');
check($repo->files['church.org/site/index.html'] === "<h1>Hello</h1>\n<p>New text</p>\n", 'edit is committed to the branch');
check(count($repo->messages) === 1, 'one commit for the turn');
$msg = reset($repo->messages);
check(strpos($msg['message'], 'Webdev agent: Change the paragraph') === 0 && $msg['author']['email'] === 'ken@example.org', 'commit names the request and the person');
$roles = array_column($v['log'], 'role');
check($roles === ['user', 'assistant', 'activity', 'assistant', 'note'], 'log: request, words, edit, answer, published');

// The listing hid the protected file; the request carried the tools and fallbacks.
$body2 = json_decode((string)$sent[1]['request']->getBody(), true);
$listing = $body2['messages'][2]['content'][0]['content'];
check(strpos($listing, '/index.html') !== false && strpos($listing, 'auth/config.php') === false, 'listing hides auth/');
check($body2['messages'][1]['content'][0]['type'] === 'thinking' && $body2['messages'][1]['content'][0]['signature'] === 'sig', 'thinking block passed back unchanged');
check($body2['fallbacks'] === 'default' && $sent[1]['request']->getHeaderLine('anthropic-beta') === 'server-side-fallback-2026-07-01', 'server-side fallback requested');
check($body2['model'] === 'claude-opus-5-5' && $body2['tools'][0]['type'] === 'text_editor_20250728', 'model and editor tool');

// ---- Tools refuse what they must.
$t = agent($repo, [], $sent);
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'view', 'path' => '/auth/config.php']);
check($err && strpos($out, 'off-limits') !== false, 'cannot read auth/');
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'create', 'path' => '/x.php', 'file_text' => '<?php']);
check($err, 'cannot write PHP');
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'create', 'path' => '/.htaccess', 'file_text' => 'x']);
check($err, 'cannot write .htaccess');
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'view', 'path' => '/../CLAUDE.md']);
check($err, 'cannot climb out of the site');
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'create', 'path' => '/hinarios/index.html', 'file_text' => 'x']);
check($err, 'cannot write hinarios/');
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'str_replace', 'path' => '/style.css', 'old_str' => 'nope', 'new_str' => 'x']);
check($err && strpos($out, 'not found') !== false, 'str_replace with no match is an error');
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'view', 'path' => '/index.html', 'view_range' => [2, 2]]);
check(!$err && trim($out) === "2\t<p>New text</p>", 'view a line range');
list($out, $err) = $t->runTool('str_replace_based_edit_tool', ['command' => 'insert', 'path' => '/style.css', 'insert_line' => 0, 'insert_text' => '/* top */']);
check(!$err, 'insert at the top');
list($out, $err) = $t->runTool('delete_file', ['path' => '/nothere.html']);
check($err, 'delete of a missing file is an error');

// ---- A change pushed by someone else to the same file stops the publish.
$sent = [];
$b = agent($repo, [
    reply('tool_use', [edit('u1', ['command' => 'str_replace', 'path' => '/index.html', 'old_str' => 'Hello', 'new_str' => 'Welcome'])]),
    reply('end_turn', [['type' => 'text', 'text' => 'Done.']]),
], $sent);
$b->reset();
$b->send('Say Welcome');
$b->step();                                          // edit drafted
$repo->push('church.org/site/index.html', "<h1>Hi</h1>\n");
$before = count($repo->messages);
$v = run($b);
check(count($repo->messages) === $before && $repo->files['church.org/site/index.html'] === "<h1>Hi</h1>\n", 'conflicting change is not published');
check(strpos(end($v['log'])['text'], 'changed in the repository') !== false, 'and the person is told why');

// ---- Someone else's push to another file does not block.
$c = agent($repo, [
    reply('tool_use', [edit('v1', ['command' => 'create', 'path' => '/about.html', 'file_text' => "<h1>About</h1>\n"])]),
    reply('end_turn', [['type' => 'text', 'text' => 'Added a page.']]),
], $sent);
$c->send('Add an about page');
$c->step();
$repo->push('church.org/site/style.css', "body{color:red}\n");
run($c);
check(($repo->files['church.org/site/about.html'] ?? '') === "<h1>About</h1>\n" && $repo->files['church.org/site/style.css'] === "body{color:red}\n", 'unrelated push: publish goes ahead and keeps theirs');

// ---- A refusal publishes nothing.
$d = agent($repo, [
    reply('tool_use', [edit('w1', ['command' => 'create', 'path' => '/bad.html', 'file_text' => 'x'])]),
    reply('refusal', []),
], $sent);
$d->send('Something');
$v = run($d);
check(!isset($repo->files['church.org/site/bad.html']) && strpos(end($v['log'])['text'], 'declined') !== false, 'refusal: nothing published, person told');

// ---- An API error ends the turn cleanly.
$e = agent($repo, [new Response(401, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'bad key']]))], $sent);
$e->send('Hello');
$v = $e->step();
check($v['done'] && !$v['busy'] && strpos(end($v['log'])['text'], 'API key was refused') !== false, 'bad API key: turn ends with a clear note');

// ---- Not set up: no secrets.
$dir = sys_get_temp_dir() . '/siteagent-test-' . bin2hex(random_bytes(4));
$f = new SiteAgent(['site_name' => 'T', 'domain' => 'e.org', 'repo' => 'o/r', 'site_dir' => 's', 'email' => 'a@b.c', 'state_dir' => $dir, 'secrets_file' => "$dir/missing.json"]);
check(!$f->ready(), 'not ready without secrets');
try { $f->send('hi'); check(false, 'send refused when not set up'); } catch (SiteAgentError $x) { check(true, 'send refused when not set up'); }

// ---- People have separate conversations.
$g = agent($repo, [], $sent, 'other@example.org');
check($g->view()['log'] === [], 'each person has their own conversation');

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
