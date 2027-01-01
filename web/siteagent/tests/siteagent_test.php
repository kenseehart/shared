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
    static function sha($s) { return sha1('blob ' . strlen($s) . "\0" . $s); }    // as git names it
    public $blobs = [];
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
        if ($method === 'POST' && $path === '/git/blobs') {
            $t = base64_decode($body['content']);
            $this->blobs[self::sha($t)] = $t;
            return [201, ['sha' => self::sha($t)]];
        }
        if ($method === 'GET' && preg_match('#^/compare/(\w+)\.\.\.(\w+)$#', $path, $m)) {
            $order = array_keys($this->commits);
            return [200, ['status' => array_search($m[1], $order) <= array_search($m[2], $order) ? 'ahead' : 'behind']];
        }
        if ($method === 'POST' && $path === '/git/trees') {
            preg_match('#^T:(\w+):$#', $body['base_tree'], $m);
            $files = $this->commits[$m[1]];
            foreach ($body['tree'] as $e) {
                if (array_key_exists('sha', $e) && $e['sha'] === null) unset($files[$e['path']]);
                elseif (isset($e['sha'])) $files[$e['path']] = $this->blob($e['sha']);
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
        if ($method === 'POST' && $path === '/git/refs') {
            if (isset($this->tags[$body['ref']])) return [422, null];
            $this->tags[$body['ref']] = $body['sha'];
            return [201, []];
        }
        if ($method === 'GET' && preg_match('#^/git/matching-refs/(tags/.+)$#', $path, $m)) {
            $out = [];
            foreach ($this->tags as $ref => $sha) if (strpos($ref, "refs/$m[1]") === 0) $out[] = ['ref' => $ref, 'object' => ['type' => 'tag', 'sha' => "note-$sha"]];
            return [200, $out];
        }
        if ($method === 'GET' && preg_match('#^/git/tags/note-(\w+)$#', $path, $m)) return [200, ['object' => ['type' => 'commit', 'sha' => $m[1]]]];
        if ($method === 'PATCH' && $path === '/git/refs/heads/main') {
            $this->head = $body['sha'];
            $this->files = $this->commits[$body['sha']];
            return [200, []];
        }
        return [404, null];
    }
    function blob($sha) {
        if (isset($this->blobs[$sha])) return $this->blobs[$sha];
        foreach ($this->commits as $files) foreach ($files as $t) if (self::sha($t) === $sha) return $t;
        throw new Exception("GitHub has no blob $sha");
    }
    public $pending = [];
    public $tags = [];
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

function reply($stop, array $content, array $usage = [], $model = 'claude-opus-5-5') {
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_' . bin2hex(random_bytes(3)), 'type' => 'message', 'role' => 'assistant', 'model' => $model,
        'stop_reason' => $stop, 'stop_sequence' => null, 'content' => $content, 'usage' => $usage + ['input_tokens' => 1, 'output_tokens' => 1],
    ]));
}
function edit($id, array $input) { return ['type' => 'tool_use', 'id' => $id, 'name' => 'str_replace_based_edit_tool', 'input' => $input]; }

$sent = [];
function agent($repo, array $replies, &$sent, $email = 'ken@example.org', $state = null, array $more = []) {
    static $dir;
    $dir = $state ?: ($dir ?: sys_get_temp_dir() . '/siteagent-test-' . bin2hex(random_bytes(4)));
    $stack = HandlerStack::create(new MockHandler($replies));
    $stack->push(Middleware::history($sent));
    $client = new Anthropic\Client(apiKey: 'test', requestOptions: ['transporter' => new GuzzleHttp\Client(['handler' => $stack])]);
    return new SiteAgent($more + [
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

// ---- What was published: when it is live, and undoing it.
$dir = sys_get_temp_dir() . '/siteagent-test-' . bin2hex(random_bytes(4));
$repo = new FakeRepo(['church.org/site/index.html' => "<h1>One</h1>\n", 'church.org/site/old.html' => 'old']);
$deployed = 'c0';
$live = ['deployed' => function () use (&$deployed) { return $deployed; }];
$h = agent($repo, [
    reply('tool_use', [edit('x1', ['command' => 'str_replace', 'path' => '/index.html', 'old_str' => 'One', 'new_str' => 'Two']),
                       edit('x2', ['command' => 'create', 'path' => '/new.html', 'file_text' => 'new']), ['type' => 'tool_use', 'id' => 'x3', 'name' => 'delete_file', 'input' => ['path' => '/old.html']]]),
    reply('end_turn', [['type' => 'text', 'text' => 'Done.']]),
    reply('end_turn', [['type' => 'text', 'text' => 'Fine.']]),
], $sent, 'ken@example.org', $dir, $live);
$h->send('Make it two');
run($h);
list($c) = $h->changes();
check($c['request'] === 'Make it two' && $c['by'] === 'ken@example.org' && $c['files'] === ['/index.html', '/new.html', '/old.html'] && $c['live'] === null, 'a published change is listed, and is not live yet');
$calls = count($repo->calls);
$h->changes();
check(count($repo->calls) === $calls, 'GitHub is asked once per deploy, not once per look');
$first = $c['commit'];
$repo->push('church.org/site/style.css', 'x');
$deployed = $repo->head;
check($h->changes()[0]['live'] !== null, 'it is live once the site is built from it, or from a later commit');
$h->undo($first);
check($repo->files['church.org/site/index.html'] === "<h1>One</h1>\n" && $repo->files['church.org/site/old.html'] === 'old' && !isset($repo->files['church.org/site/new.html'])
    && $repo->files['church.org/site/style.css'] === 'x', 'undo puts back what was changed, added and deleted, and nothing else');
list($u, $c) = $h->changes();
check($c['undone'] === $u['commit'] && $u['undoes'] === $first && $u['live'] === null, 'the undo is a change of its own');
try { $h->undo($first); check(false, 'undone twice'); } catch (SiteAgentError $x) { check(strpos($x->getMessage(), 'already') !== false, 'not undone twice'); }
$h->undo($u['commit']);
check($repo->files['church.org/site/index.html'] === "<h1>Two</h1>\n" && !isset($repo->files['church.org/site/old.html']), 'an undo can be undone');
$h->send('Thanks');
run($h);
check(strpos((string)end($sent)['request']->getBody(), 'I undid this published change: Make it two') !== false, 'Claude is told of the undo');
$again = $h->changes()[0]['commit'];
$repo->push('church.org/site/index.html', "<h1>Three</h1>\n");
$before = $repo->head;
try { $h->undo($again); check(false, 'undid over a later change'); } catch (SiteAgentError $x) { check($repo->head === $before && strpos($x->getMessage(), 'changed again') !== false, 'a file changed since stops the undo'); }
$other = agent($repo, [], $sent, 'other@example.org', $dir, $live);
check(count($other->changes()) === 3 && $other->view()['log'] === [], 'everybody sees what was published');

// ---- Pictures.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$dir = sys_get_temp_dir() . '/siteagent-test-' . bin2hex(random_bytes(4));
$repo = new FakeRepo(['church.org/site/index.html' => 'home', 'church.org/site/images/our-garden.png' => 'another']);
$p = agent($repo, [
    reply('tool_use', [edit('p1', ['command' => 'view', 'path' => '/']), edit('p2', ['command' => 'create', 'path' => '/index.html', 'file_text' => '<img src="/images/our-garden-2.png" alt="The garden">']),
                       ['type' => 'tool_use', 'id' => 'p3', 'name' => 'delete_file', 'input' => ['path' => '/images/two.png']]]),
    reply('end_turn', [['type' => 'text', 'text' => 'There it is.']]),
], $sent, 'ken@example.org', $dir);
foreach (['<svg xmlns="http://www.w3.org/2000/svg"/>', '<?php echo 1;', ''] as $bad) {
    try { $p->picture('x.png', $bad); check(false, 'took what is no picture'); } catch (SiteAgentError $x) { check(true, 'what is no picture is refused, whatever its name'); }
}
$p->picture('Our Garden.PNG', $png);
check($p->picture('../two.php', $png)['pictures'] === ['our-garden.png', 'two.png'], 'pictures wait for the request, under plain names');
$p->send('Put the garden on the home page');
run($p);
$first = json_decode((string)$sent[count($sent) - 2]['request']->getBody(), true)['messages'][0]['content'];
check($first[0]['type'] === 'image' && strpos($first[1]['text'], '/images/our-garden-2.png, 1 by 1') !== false && end($first)['text'] === 'Put the garden on the home page', 'Claude sees the picture and where it will be');
check($repo->files['church.org/site/images/our-garden-2.png'] === $png && $repo->files['church.org/site/images/our-garden.png'] === 'another', 'it is published, not over another of that name');
check(!isset($repo->files['church.org/site/images/two.png']) && $p->view()['pictures'] === [], 'one that Claude takes out is not');
$p->undo($p->changes()[0]['commit']);
check(!isset($repo->files['church.org/site/images/our-garden-2.png']) && $repo->files['church.org/site/index.html'] === 'home', 'and an undo takes it off again');

// ---- What it costs.
$dir = sys_get_temp_dir() . '/siteagent-test-' . bin2hex(random_bytes(4));
$use = ['input_tokens' => 1000, 'output_tokens' => 2000, 'cache_creation_input_tokens' => 4000, 'cache_read_input_tokens' => 10000];
$m = agent($repo, [reply('tool_use', [edit('m1', ['command' => 'view', 'path' => '/'])], $use), reply('end_turn', [['type' => 'text', 'text' => 'Ok.']], $use, 'claude-opus-4-8')], $sent, 'ken@example.org', $dir, ['month_usd' => 1]);
$m->send('Look');
run($m);
$l = $m->ledger();
check(abs($l['usd'] - (0.066 + 0.085)) < 1e-9 && $l['requests'] === 1, 'the calls are counted at each model\'s price, a request once');
$full = agent($repo, [], $sent, 'ken@example.org', $dir, ['month_usd' => 0.1]);
try { $full->send('More'); check(false, 'over the limit'); } catch (SiteAgentError $x) { check(strpos($x->getMessage(), 'used up') !== false, 'nothing starts over the month\'s limit'); }
$near = agent($repo, [], $sent, 'ken@example.org', $dir, ['month_usd' => 0.4]);
$near->send('More');
check(strpos(json_encode(run($near)), 'used up') !== false && $near->ledger()['usd'] === $l['usd'], 'nor a call that could pass it');
check(agent($repo, [], $sent, 'ken@example.org', $dir)->ledger() === $l, 'without a limit it is counted too');

// ---- A site with a test site: Publish sends what was changed here, and nothing else, to the live one.
$S = 'church.org/site/';
$repo = new FakeRepo(["{$S}index.html" => 'one <link href="style.css?v=1">', "{$S}terry.html" => 'terry', "{$S}style.css" => 'v1', "{$S}x.php" => 'old code']);
$built = ['stage' => 'c0', 'live' => 'c0'];
$clock = gmmktime(12, 0, 0, 1, 2, 2027);
$dir = sys_get_temp_dir() . '/siteagent-test-' . bin2hex(random_bytes(4));
$two = function ($open = true) use (&$built, &$clock) {
    return ['domain' => 'stage.example.org', 'deployed' => function () use (&$built) { return $built['stage']; }, 'now' => function () use (&$clock) { return $clock; },
            'live' => ['domain' => 'example.org', 'commit' => function () use (&$built) { return $built['live']; }, 'open' => $open, 'why' => 'Not before Ken says so.'], 'off_limits' => 'the sign-in', 'people' => 'Terry'];
};
$say = function ($what, array $edits, $open = true) use (&$repo, &$sent, $dir, $two, &$built) {
    $calls = [];
    foreach ($edits as $i => $e) $calls[] = $e === null ? null : (isset($e['command']) ? edit("r$i", $e) : ['type' => 'tool_use', 'id' => "r$i", 'name' => 'delete_file', 'input' => $e]);
    $a = agent($repo, [reply('tool_use', $calls), reply('end_turn', [['type' => 'text', 'text' => 'Done.']])], $sent, 'terry@example.org', $dir, $two($open) + []);
    $a->send($what);
    $v = run($a);
    $built['stage'] = $repo->head;
    return $v;
};
$look = function ($open = true) use (&$repo, &$sent, $dir, $two) { return agent($repo, [], $sent, 'ken@example.org', $dir, $two($open)); };      // each request of the page is a new one
$no = function ($fn, $why, $what) use (&$repo) {
    $tags = count($repo->tags);
    try { $fn(); check(false, $what); } catch (SiteAgentError $x) { check(strpos($x->getMessage(), $why) !== false && count($repo->tags) === $tags, $what . ' (' . $x->getMessage() . ')'); }
};
$put = function ($path, $old, $new) { return ['command' => 'str_replace', 'path' => $path, 'old_str' => $old, 'new_str' => $new]; };

check($look()->waiting()['files'] === [] && $look()->waiting()['blocked'] === null, 'nothing waits before anything was changed');
$p = $look()->systemPrompt();
check(strpos($p, 'https://stage.example.org') !== false && strpos($p, 'stays as it is until someone presses Publish') !== false && strpos($p, 'goes live') === false && strpos($p, 'church') === false && strpos($p, 'hinarios player') === false, 'Claude is told of the test site, and nothing of a church');
$repo->push("{$S}x.php", 'new code, not released');
$v = $say('Two', [$put('/index.html', 'one', 'two')]);
check(strpos(end($v['log'])['text'], 'for the test site') !== false && $repo->tags === [], 'a change goes to the test site only, and says so');
$w = $look()->waiting();
check(array_keys($w['files']) === ['index.html'] && count($w['changes']) === 1 && $w['blocked'] === null && $w['sent'] === null, 'it waits for Publish');
$no(function () use ($look, $w) { $look(false)->release($w['stage']); }, 'Not before Ken', 'nobody can publish before it is open');
$no(function () use ($look) { $look()->release('c0'); }, 'has changed since', 'what was not looked at is not published');
$look()->release($w['stage']);
$tag = 'refs/tags/deploy-20270102-1200';
$r = $repo->commits[$repo->tags[$tag]];
check($r["{$S}index.html"] === $repo->files["{$S}index.html"] && $r["{$S}x.php"] === 'old code', 'the release is the live site with that file, without the code that is not released');
$m = $repo->messages[$repo->tags[$tag]];
check($m['parents'] === ['c0'] && preg_match('/^Published-From: ' . $w['stage'] . '$/m', $m['message']) === 1 && strpos($m['message'], 'ken@example.org') !== false, 'on top of what is live, saying which version of the test site it is from, and who pressed it');
check($look()->waiting()['sent'] === ['at' => $clock, 'late' => false], 'it is on its way');
$no(function () use ($look, $w) { $look()->release($w['stage']); }, 'still on its way', 'not twice');
$clock += 1300;
check($look()->waiting()['sent']['late'] === true, 'after 20 minutes it is late');
$built['live'] = $repo->tags[$tag];
$w = $look()->waiting();
check($w['files'] === [] && $w['sent'] === null && $w['changes'] === [], 'once it is live nothing waits');

// undone before it was published: nothing to publish
$say('Three', [$put('/index.html', 'two', 'three')]);
$look()->undo($look()->changes()[0]['commit']);
check(count($look()->waiting()['files']) === 1, 'the undo is not on the test site yet');
$built['stage'] = $repo->head;
check($look()->waiting()['files'] === [], 'undone: nothing waits');

// several changes of one file, a new page, a deleted one and a picture
$say('Four', [$put('/index.html', 'two', 'four'), ['command' => 'create', 'path' => '/new.html', 'file_text' => '<a href="/">home</a> <a href="index.html#x">x</a> <a href="https://a.b/c.css">y</a> <img src="/missing.png">']]);
$say('Five', [$put('/index.html', 'four', 'five'), ['path' => '/terry.html']]);
$w = $look()->waiting();
check(array_keys($w['files']) === ['index.html', 'new.html', 'terry.html'] && $w['files']['terry.html'] === null && count($w['changes']) === 2, 'changes add up');
$repo->tags['refs/tags/deploy-' . gmdate('Ymd-Hi', $clock - 60)] = $repo->head;
$no(function () use ($look, $w) { $look()->release($w['stage']); }, 'Another release', 'not while another release is on its way');
$clock += 1300;
$look()->release($w['stage']);
$r = $repo->commits[end($repo->tags)];
check(strpos($r["{$S}index.html"], 'five') === 0 && !isset($r["{$S}terry.html"]) && isset($r["{$S}new.html"]) && $r["{$S}x.php"] === 'old code', 'and go live together');
$built['live'] = end($repo->tags);

// someone else's work on the same file, or that the page needs
$repo->push("{$S}index.html", str_replace('five', 'FIVE', $repo->files["{$S}index.html"]));
$say('Six', [$put('/index.html', 'FIVE', 'six')]);
$w = $look()->waiting();
check(strpos($w['blocked'], "/index.html also has changes") === 0, 'a file that someone else changed too is not published');
$no(function () use ($look, $w) { $look()->release($w['stage']); }, 'also has changes', 'nor by asking for it');
$built['live'] = $repo->head;                       // released by its owner
check($look()->waiting()['files'] === [], 'until the owner releases it');
$clock += 1300;
$repo->push("{$S}style.css", 'v2');
$say('Seven', [$put('/index.html', 'six', 'seven')]);
$no(function () use ($look) { $look()->release($look()->waiting()['stage']); }, 'style.css, and example.org has an older one', 'nor a page whose style is not live yet');
$say('Eight', [['command' => 'create', 'path' => '/style.css', 'file_text' => 'v3']]);
check(strpos($look()->waiting()['blocked'], '/style.css also has') === 0, 'a style changed by both waits for the owner');
$built['live'] = null;
check(strpos($look()->waiting()['blocked'], "doesn't say which version") !== false && count($look()->waiting()['changes']) === count($look()->changes()), 'a live site that does not say what it is: nothing is published, and nothing is called live');
$no(function () use ($look) { $look()->release('x'); }, "doesn't say", 'nor by asking for it');
// A new site each time: what Undo puts back may be someone else's, and someone else's work alone never stops the button.
$new = function () use (&$repo, &$built, &$clock, $dir, $S) {
    $repo = new FakeRepo(["{$S}index.html" => 'one', "{$S}terry.html" => 'terry']);
    $built = ['stage' => 'c0', 'live' => 'c0'];
    foreach (glob("$dir/*.json") as $f) unlink($f);
    $clock += 5000;
};
$undo = function ($i = 0) use ($look, &$built, &$repo) { $look()->undo($look()->changes()[$i]['commit']); $built['stage'] = $repo->head; };
$send = function () use ($look, &$built, &$repo) { $look()->release($look()->waiting()['stage']); $built['live'] = end($repo->tags); $look()->waiting(); };
$new();
$repo->push("{$S}draft.html", 'not released');
$say('Delete the draft', [['path' => '/draft.html']]);
$undo();
check($look()->waiting()['files'] === [], 'an undo that puts back a page of someone else, not released, sends nothing');
$new();
$repo->push("{$S}index.html", 'one, with new prices');
$say('Take the prices out', [$put('/index.html', ', with new prices', '')]);
$undo();
$say('More', [$put('/terry.html', 'terry', 'Terry')]);
check(array_keys($look()->waiting()['files']) === ['terry.html'] && $look()->waiting()['blocked'] === null, 'nor their words in a page, and the rest can go');
$say('Prices', [$put('/index.html', 'prices', 'PRICES')]);
check(strpos($look()->waiting()['blocked'], '/index.html also has') === 0, 'a change on top of them waits for the owner');
$undo();
check(array_keys($look()->waiting()['files']) === ['terry.html'] && $look()->waiting()['blocked'] === null, 'until it is undone');
$new();
$say('Two', [$put('/index.html', 'one', 'two')]);
$send();
$repo->push("{$S}index.html", 'two, by someone else');
$say('More', [$put('/terry.html', 'terry', 'Terry')]);
check(array_keys($look()->waiting()['files']) === ['terry.html'] && $look()->waiting()['blocked'] === null, "someone else's change after one that is live stops nothing either");
$new();
$say('Two', [$put('/index.html', 'one', 'two')]);
$send();
$undo();
check(array_keys($look()->waiting()['files']) === ['index.html'] && $look()->waiting()['blocked'] === null, 'published, then undone: the undo waits');
$clock += 1300;
$send();
check($repo->commits[$built['live']]["{$S}index.html"] === 'one', 'and goes live');
$undo(0);
check(array_keys($look()->waiting()['files']) === ['index.html'] && $look()->waiting()['blocked'] === null, 'so does the undo of that');
$new();
$say('Two', [$put('/index.html', 'one', 'two')]);
$undo();
$undo();
check(count($look()->waiting()['files']) === 1 && $look()->waiting()['blocked'] === null, 'undone and done again, before it was ever live: it waits once');
$send();
$clock += 90000;
$built['live'] = 'c0';
check($look()->waiting()['sent'] === null && count($look()->waiting()['files']) === 1, 'taken back by the owner a day later: not "still on its way"');

try { agent($repo, [], $sent, 'a@b.c', $dir)->waiting(); check(false, 'no test site'); } catch (SiteAgentError $x) { check(true, 'a site without a test site has no second step'); }

// The church site's words are as they were (Ken, 2027-01-01: this must not change it).
check(hash('sha256', agent($repo, [], $sent, 'a@b.c', $dir)->systemPrompt()) === '3daceb1e68144a0b1bfb20a8ae6407b87c11a89354960218949729a37bd6d5aa', 'without live, Claude is told exactly what it was told before');

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
