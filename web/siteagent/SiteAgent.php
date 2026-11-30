<?php
// SiteAgent: the webdev Claude agent for the siteauth sites.
//
// A person with the site.publish privilege chats with Claude, which reads and
// edits the site's files in its GitHub repo. Each finished turn becomes one
// commit on the site's branch, and the site's own deploy puts it live.
//
// The page drives the loop one model call per request (step()), so no single
// request runs long on shared hosting. The conversation and the turn's
// uncommitted edits are kept in a JSON file per person, outside the web root.
//
// Needs: the official Anthropic PHP SDK (composer.json here), an Anthropic API
// key and a GitHub token with contents read/write on the repo, both in a JSON
// file outside the web root (see README.md). PHP 8.1+.

final class SiteAgentError extends Exception {}

final class SiteAgent
{
    const MODEL = 'claude-opus-5-5';
    const EDIT_TOOL = 'str_replace_based_edit_tool';
    const MAX_STEPS = 40;            // model calls in one turn
    const MAX_FILE_BYTES = 300000;
    const MAX_REQUEST_CHARS = 8000;
    const STALE_SECONDS = 600;       // a step that died mid-call
    const TEXT_EXT = ['html', 'htm', 'css', 'js', 'mjs', 'svg', 'txt', 'md', 'json', 'xml', 'webmanifest', 'csv'];

    private $cfg;
    private $state;
    private $file;
    private $client;
    private $tree = null;

    /**
     * $cfg: site_name, domain, repo ("owner/name"), site_dir (the site's folder
     * in the repo), email (the signed-in person), state_dir, secrets_file.
     * Optional: branch ('main'), protected (top-level folders the agent may not
     * touch), model, effort, client (an Anthropic\Client), github (callable
     * fn(string $method, string $path, ?array $body): array{int, mixed}), now.
     */
    public function __construct(array $cfg)
    {
        $cfg += [
            'branch' => 'main',
            'protected' => ['auth', 'hinarios', 'webdev'],
            'model' => self::MODEL,
            'effort' => 'medium',
            'client' => null,
            'github' => null,
            'now' => null,
            'secrets' => null,
        ];
        foreach (['site_name', 'domain', 'repo', 'site_dir', 'email', 'state_dir'] as $k) {
            if (empty($cfg[$k])) throw new SiteAgentError("SiteAgent config needs $k");
        }
        $cfg['site_dir'] = trim($cfg['site_dir'], '/');
        if ($cfg['secrets'] === null) {
            $cfg['secrets'] = [];
            if (!empty($cfg['secrets_file']) && is_file($cfg['secrets_file'])) {
                $s = json_decode((string)file_get_contents($cfg['secrets_file']), true);
                if (is_array($s)) $cfg['secrets'] = $s;
            }
        }
        $this->cfg = $cfg;
        $dir = rtrim($cfg['state_dir'], '/');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new SiteAgentError("cannot create $dir");
        }
        $this->file = $dir . '/' . hash('sha256', strtolower($cfg['email'])) . '.json';
        $this->load();
    }

    /** True when the API key and the GitHub token are both in place. */
    public function ready()
    {
        return !empty($this->cfg['secrets']['anthropic_api_key']) && !empty($this->cfg['secrets']['github_token']);
    }

    /** What the chat page shows. */
    public function view()
    {
        return [
            'ready' => $this->ready(),
            'busy' => $this->state['pending'],
            'log' => $this->state['log'],
        ];
    }

    public function send($text)
    {
        $text = trim((string)$text);
        if ($text === '') throw new SiteAgentError('Type a request first.');
        if (mb_strlen($text) > self::MAX_REQUEST_CHARS) throw new SiteAgentError('That request is too long.');
        if (!$this->ready()) throw new SiteAgentError('The agent is not set up yet.');
        $this->withLock(function () use ($text) {
            $this->load();
            if ($this->state['pending'] && !$this->stale()) throw new SiteAgentError('Still working on the last request.');
            $this->state['messages'][] = ['role' => 'user', 'content' => $text];
            $this->state['log'][] = ['role' => 'user', 'text' => $text, 'at' => $this->now()];
            $this->state['pending'] = true;
            $this->state['steps'] = 0;
            $this->state['request'] = $text;
            $this->state['running_since'] = null;
            $this->save();
        });
        return $this->view();
    }

    public function reset()
    {
        $this->withLock(function () {
            $this->state = self::blank();
            $this->save();
        });
        return $this->view();
    }

    /** One model call, and the tools it asks for. Returns the view, with done. */
    public function step()
    {
        $lock = fopen($this->file . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $this->view() + ['done' => false];
        }
        try {
            $this->load();
            if (!$this->state['pending']) return $this->view() + ['done' => true];
            if ($this->state['steps'] >= self::MAX_STEPS) {
                $this->note('I stopped because this request took too many steps. Tell me how you would like me to go on.');
                $this->finishTurn();
                $this->save();
                return $this->view() + ['done' => true];
            }
            $this->state['running_since'] = $this->now();
            $this->save();
            $done = $this->callModel();
            $this->state['running_since'] = null;
            $this->save();
            return $this->view() + ['done' => $done];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ------------------------------------------------------------------
    // The model

    public function systemPrompt()
    {
        $c = $this->cfg;
        $off = implode(', ', array_map(function ($p) { return "/$p/"; }, $c['protected']));
        return <<<TXT
You are the web developer's assistant for {$c['site_name']} (https://{$c['domain']}).
The person chatting with you holds the webdev role on this site and asks for changes in plain words.

How the site works: plain HTML, CSS and a little JavaScript, no build step. The editor tool
reads and changes its files; paths start at the site's root, for example "/index.html" or
"/style.css", and "/" lists every file. When you finish your answer, every change you made in
this turn is published together: it is saved to the site's repository and goes live
automatically within a few minutes. There is no separate draft or publish step.

You cannot change the sign-in, the hinarios player or this assistant ($off), PHP files or
.htaccess files, and you can only edit text files. If a request needs one of those, say so.

When you change the site:
- Read the files you are about to change first, and keep the site's look, structure and voice.
- Make it work on a phone as well as a computer.
- Never invent facts about the church or its people: names, dates, times, addresses, beliefs,
  quotes. If you need one, ask.
- Do not add trackers, analytics, third-party scripts or embeds, or forms that send data
  anywhere, unless the person asks for exactly that.
- Keep pages accessible: real headings, alt text on images, readable contrast.
- Pages that should show who is signed in load /auth/badge.js; keep that script tag.
- If a request is unclear, ask one short question before changing anything.

When you are done, say in a few plain sentences what you changed, or that you changed nothing.
TXT;
    }

    public function tools()
    {
        return [
            ['type' => 'text_editor_20250728', 'name' => self::EDIT_TOOL, 'max_characters' => self::MAX_FILE_BYTES],
            [
                'name' => 'delete_file',
                'description' => "Delete one of the site's files. The deletion is published with the rest of this turn's changes.",
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['path' => ['type' => 'string', 'description' => 'Path from the site root, e.g. /old-page.html']],
                    'required' => ['path'],
                    'additionalProperties' => false,
                ],
                'strict' => true,
            ],
        ];
    }

    private function client()
    {
        if ($this->client) return $this->client;
        if ($this->cfg['client']) return $this->client = $this->cfg['client'];
        return $this->client = new \Anthropic\Client(apiKey: $this->cfg['secrets']['anthropic_api_key']);
    }

    /** Returns true when the turn is over. */
    private function callModel()
    {
        try {
            $r = $this->client()->beta->messages->create(
                model: $this->cfg['model'],
                maxTokens: 16000,
                system: $this->systemPrompt(),
                tools: $this->tools(),
                messages: $this->state['messages'],
                outputConfig: ['effort' => $this->cfg['effort']],
                cacheControl: ['type' => 'ephemeral'],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (\Anthropic\Core\Exceptions\AuthenticationException $e) {
            return $this->fail("The Anthropic API key was refused. Nothing was changed.");
        } catch (\Anthropic\Core\Exceptions\PermissionDeniedException $e) {
            return $this->fail("The Anthropic API key isn't allowed to use this model. Nothing was changed.");
        } catch (\Anthropic\Core\Exceptions\RateLimitException $e) {
            return $this->fail("Claude is busy right now (rate limit). Try again in a minute.");
        } catch (\Anthropic\Core\Exceptions\BadRequestException $e) {
            return $this->fail("Claude couldn't take that request: " . $e->getMessage());
        } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
            return $this->fail("Claude couldn't be reached just now. Try again in a minute.");
        } catch (\Anthropic\Core\Exceptions\APIConnectionException $e) {
            return $this->fail("Claude couldn't be reached just now. Try again in a minute.");
        }

        // Pass every block back unchanged (thinking, fallback and tool blocks too).
        $content = json_decode(json_encode($r->content), true);
        $this->state['messages'][] = ['role' => 'assistant', 'content' => $content];
        $text = [];
        foreach ($content as $b) {
            if ($b['type'] === 'text' && trim($b['text']) !== '') $text[] = $b['text'];
        }
        if ($text) $this->state['log'][] = ['role' => 'assistant', 'text' => implode("\n\n", $text), 'at' => $this->now()];
        $this->state['steps']++;

        switch ($r->stopReason) {
            case 'tool_use':
                $results = [];
                foreach ($content as $b) {
                    if ($b['type'] !== 'tool_use') continue;
                    list($out, $err) = $this->runTool($b['name'], (array)$b['input']);
                    $res = ['type' => 'tool_result', 'tool_use_id' => $b['id'], 'content' => $out];
                    if ($err) $res['is_error'] = true;
                    $results[] = $res;
                }
                $this->state['messages'][] = ['role' => 'user', 'content' => $results];
                return false;
            case 'pause_turn':
                return false;
            case 'refusal':
                $this->state['draft'] = [];
                $this->note("Claude declined this request, so nothing was changed.");
                $this->finishTurn();
                return true;
            case 'max_tokens':
                $this->note("That answer ran too long and was cut off.");
                $this->finishTurn();
                return true;
            default:
                $this->finishTurn();
                return true;
        }
    }

    private function fail($why)
    {
        $this->note($why);
        $this->state['draft'] = [];
        $this->state['pending'] = false;
        $this->resetTurn();
        return true;
    }

    // ------------------------------------------------------------------
    // Tools

    /** @return array{string, bool} the result text and whether it is an error */
    public function runTool($name, array $in)
    {
        try {
            if ($name === 'delete_file') {
                $rel = $this->writable($in['path'] ?? '');
                if ($this->read($rel) === null) return ["{$in['path']} does not exist.", true];
                $this->state['draft'][$rel] = null;
                $this->activity("Deleted /$rel");
                return ["Deleted /$rel.", false];
            }
            if ($name !== self::EDIT_TOOL) return ["Unknown tool $name.", true];
            $cmd = $in['command'] ?? '';
            switch ($cmd) {
                case 'view':
                    return [$this->viewPath($in['path'] ?? '/', $in['view_range'] ?? null), false];
                case 'create':
                    $rel = $this->writable($in['path'] ?? '');
                    $this->put($rel, (string)($in['file_text'] ?? ''));
                    $this->activity("Wrote /$rel");
                    return ["Wrote /$rel.", false];
                case 'str_replace':
                    $rel = $this->writable($in['path'] ?? '');
                    $text = $this->read($rel);
                    if ($text === null) return ["/$rel does not exist.", true];
                    $old = (string)($in['old_str'] ?? '');
                    $n = $old === '' ? 0 : substr_count($text, $old);
                    if ($n === 0) return ["old_str was not found in /$rel.", true];
                    if ($n > 1) return ["old_str appears $n times in /$rel; include more context so it is unique.", true];
                    $pos = strpos($text, $old);
                    $this->put($rel, substr_replace($text, (string)($in['new_str'] ?? ''), $pos, strlen($old)));
                    $this->activity("Edited /$rel");
                    return ["Edited /$rel.", false];
                case 'insert':
                    $rel = $this->writable($in['path'] ?? '');
                    $text = $this->read($rel);
                    if ($text === null) return ["/$rel does not exist.", true];
                    $lines = explode("\n", $text);
                    $at = (int)($in['insert_line'] ?? -1);
                    if ($at < 0 || $at > count($lines)) return ["insert_line must be between 0 and " . count($lines) . ".", true];
                    $new = (string)($in['insert_text'] ?? $in['new_str'] ?? '');
                    array_splice($lines, $at, 0, explode("\n", rtrim($new, "\n")));
                    $this->put($rel, implode("\n", $lines));
                    $this->activity("Edited /$rel");
                    return ["Inserted after line $at of /$rel.", false];
                default:
                    return ["Unsupported command $cmd.", true];
            }
        } catch (SiteAgentError $e) {
            return [$e->getMessage(), true];
        }
    }

    private function viewPath($path, $range)
    {
        $rel = $this->rel($path, true);
        $this->readable($rel);
        $files = $this->files();
        if ($rel === '' || !isset($files[$rel])) {
            $prefix = $rel === '' ? '' : "$rel/";
            $out = [];
            foreach ($files as $p => $size) {
                if ($prefix === '' || strpos($p, $prefix) === 0) {
                    if (!$this->isProtected($p)) $out[] = "/$p\t$size bytes";
                }
            }
            if ($out) return implode("\n", $out);
            if ($rel !== '') throw new SiteAgentError("/$rel does not exist.");
            return '(no files)';
        }
        $text = $this->read($rel);
        if ($text === null) throw new SiteAgentError("/$rel does not exist.");
        $lines = explode("\n", $text);
        $from = 1;
        $to = count($lines);
        if (is_array($range) && count($range) === 2) {
            $from = max(1, (int)$range[0]);
            $to = (int)$range[1] === -1 ? count($lines) : min(count($lines), (int)$range[1]);
        }
        $out = [];
        for ($i = $from; $i <= $to; $i++) $out[] = sprintf('%6d', $i) . "\t" . $lines[$i - 1];
        return implode("\n", $out);
    }

    /** Normalised path from the site root, without the leading slash. */
    public function rel($path, $allowRoot = false)
    {
        $p = trim(str_replace('\\', '/', (string)$path));
        if (strpos($p, "\0") !== false) throw new SiteAgentError('Bad path.');
        $parts = [];
        foreach (explode('/', $p) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..' || $seg[0] === '.') throw new SiteAgentError("$path is not a path this assistant can use.");
            $parts[] = $seg;
        }
        $rel = implode('/', $parts);
        if ($rel === '' && !$allowRoot) throw new SiteAgentError('Give a file path, e.g. /index.html.');
        return $rel;
    }

    private function isProtected($rel)
    {
        $first = explode('/', $rel)[0];
        return in_array($first, $this->cfg['protected'], true) || preg_match('/\.(php|phtml|phar)$/i', $rel) || basename($rel) === '.htaccess';
    }

    private function readable($rel)
    {
        if ($rel !== '' && $this->isProtected($rel)) throw new SiteAgentError("/$rel is off-limits to this assistant.");
        return $rel;
    }

    private function writable($path)
    {
        $rel = $this->readable($this->rel($path));
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if (!in_array($ext, self::TEXT_EXT, true)) {
            throw new SiteAgentError("Only text files (" . implode(', ', self::TEXT_EXT) . ") can be changed here.");
        }
        return $rel;
    }

    private function put($rel, $text)
    {
        if (strlen($text) > self::MAX_FILE_BYTES) throw new SiteAgentError("/$rel would be larger than " . self::MAX_FILE_BYTES . " bytes.");
        if (!mb_check_encoding($text, 'UTF-8')) throw new SiteAgentError('The new text is not valid UTF-8.');
        if (!array_key_exists($rel, $this->state['seen'])) {
            $f = $this->files(true);
            $this->state['seen'][$rel] = isset($f[$rel]) ? $this->tree[$rel]['sha'] : null;
        }
        $this->state['draft'][$rel] = $text;
    }

    /** The file's text in this turn (draft first), or null. */
    private function read($rel)
    {
        if (array_key_exists($rel, $this->state['draft'])) return $this->state['draft'][$rel];
        $this->files(true);
        if (!isset($this->tree[$rel])) return null;
        $t = $this->tree[$rel];
        if ($t['size'] > self::MAX_FILE_BYTES) throw new SiteAgentError("/$rel is too large to edit here.");
        list($st, $blob) = $this->gh('GET', "/git/blobs/{$t['sha']}", null);
        if ($st !== 200) throw new SiteAgentError("Couldn't read /$rel from the repository (HTTP $st).");
        $text = base64_decode(str_replace("\n", '', $blob['content']));
        if ($text === false || strpos($text, "\0") !== false || !mb_check_encoding($text, 'UTF-8')) {
            throw new SiteAgentError("/$rel is not a text file.");
        }
        if (!array_key_exists($rel, $this->state['seen'])) $this->state['seen'][$rel] = $t['sha'];
        return $text;
    }

    /** path => size for the turn's view of the site (repo plus draft). */
    private function files($repoOnly = false)
    {
        if ($this->tree === null) {
            if (!$this->state['base']) $this->state['base'] = $this->head();
            $this->tree = $this->siteTree($this->state['base']);
        }
        $out = [];
        foreach ($this->tree as $p => $t) $out[$p] = $t['size'];
        if ($repoOnly) return $out;
        foreach ($this->state['draft'] as $p => $text) {
            if ($text === null) unset($out[$p]);
            else $out[$p] = strlen($text);
        }
        ksort($out);
        return $out;
    }

    // ------------------------------------------------------------------
    // GitHub

    private function gh($method, $path, $body)
    {
        $url = '/repos/' . $this->cfg['repo'] . $path;
        if ($this->cfg['github']) return call_user_func($this->cfg['github'], $method, $url, $body);
        $ch = curl_init('https://api.github.com' . $url);
        $headers = [
            'Accept: application/vnd.github+json',
            'Authorization: Bearer ' . $this->cfg['secrets']['github_token'],
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: siteagent',
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false) throw new SiteAgentError("GitHub couldn't be reached.");
        return [$status, json_decode($raw, true)];
    }

    private function head()
    {
        list($st, $ref) = $this->gh('GET', '/git/ref/heads/' . $this->cfg['branch'], null);
        if ($st !== 200) throw new SiteAgentError("Couldn't read the site's repository (HTTP $st). The GitHub token may lack access.");
        return $ref['object']['sha'];
    }

    /** rel path => [sha, size] for the site folder at a commit. */
    private function siteTree($commit)
    {
        list($st, $c) = $this->gh('GET', "/git/commits/$commit", null);
        if ($st !== 200) throw new SiteAgentError("Couldn't read the repository (HTTP $st).");
        $sha = $c['tree']['sha'];
        foreach (explode('/', $this->cfg['site_dir']) as $seg) {
            list($st, $t) = $this->gh('GET', "/git/trees/$sha", null);
            if ($st !== 200) throw new SiteAgentError("Couldn't read the repository (HTTP $st).");
            $next = null;
            foreach ($t['tree'] as $e) {
                if ($e['path'] === $seg && $e['type'] === 'tree') $next = $e['sha'];
            }
            if ($next === null) throw new SiteAgentError("The site folder {$this->cfg['site_dir']} is not in the repository.");
            $sha = $next;
        }
        list($st, $t) = $this->gh('GET', "/git/trees/$sha?recursive=1", null);
        if ($st !== 200) throw new SiteAgentError("Couldn't read the repository (HTTP $st).");
        $out = [];
        foreach ($t['tree'] as $e) {
            if ($e['type'] === 'blob') $out[$e['path']] = ['sha' => $e['sha'], 'size' => $e['size'] ?? 0];
        }
        return $out;
    }

    /** One commit with the turn's changes. Returns the commit sha. */
    private function commit()
    {
        $draft = $this->state['draft'];
        $head = $this->head();
        if ($head !== $this->state['base']) {
            // Someone else pushed meanwhile: go ahead only if they touched none of our files.
            $now = $this->siteTree($head);
            foreach ($draft as $rel => $_) {
                $was = $this->state['seen'][$rel] ?? null;
                $is = isset($now[$rel]) ? $now[$rel]['sha'] : null;
                if ($was !== $is) throw new SiteAgentError("/$rel changed in the repository while I was working, so nothing was published. Ask me again.");
            }
        }
        list($st, $c) = $this->gh('GET', "/git/commits/$head", null);
        if ($st !== 200) throw new SiteAgentError("Couldn't read the repository (HTTP $st).");
        $entries = [];
        foreach ($draft as $rel => $text) {
            $path = $this->cfg['site_dir'] . '/' . $rel;
            $entries[] = $text === null
                ? ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null]
                : ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'content' => $text];
        }
        list($st, $tree) = $this->gh('POST', '/git/trees', ['base_tree' => $c['tree']['sha'], 'tree' => $entries]);
        if ($st !== 201) throw new SiteAgentError("Couldn't save the changes (HTTP $st). The GitHub token may lack write access.");
        $request = preg_replace('/\s+/', ' ', (string)$this->state['request']);
        $subject = 'Webdev agent: ' . (mb_strlen($request) > 60 ? mb_substr($request, 0, 59) . '…' : $request);
        $files = implode("\n", array_map(function ($r) use ($draft) { return ($draft[$r] === null ? '- deleted ' : '- ') . $r; }, array_keys($draft)));
        list($st, $new) = $this->gh('POST', '/git/commits', [
            'message' => "$subject\n\nRequested by {$this->cfg['email']} in the {$this->cfg['site_name']} webdev agent.\n\n$files",
            'tree' => $tree['sha'],
            'parents' => [$head],
            'author' => ['name' => 'Webdev agent', 'email' => $this->cfg['email']],
        ]);
        if ($st !== 201) throw new SiteAgentError("Couldn't save the changes (HTTP $st).");
        list($st, $_) = $this->gh('PATCH', '/git/refs/heads/' . $this->cfg['branch'], ['sha' => $new['sha'], 'force' => false]);
        if ($st !== 200) throw new SiteAgentError("Couldn't publish the changes (HTTP $st). Someone may have pushed at the same moment; ask me again.");
        return $new['sha'];
    }

    // ------------------------------------------------------------------
    // State

    private static function blank()
    {
        return ['messages' => [], 'log' => [], 'pending' => false, 'steps' => 0, 'request' => '',
                'draft' => [], 'seen' => [], 'base' => null, 'running_since' => null];
    }

    private function finishTurn()
    {
        if ($this->state['draft']) {
            try {
                $sha = $this->commit();
                $names = array_map(function ($r) { return "/$r"; }, array_keys($this->state['draft']));
                $this->state['log'][] = ['role' => 'note', 'text' => 'Published ' . implode(', ', $names) . '. It shows on the site once the deploy finishes.', 'at' => $this->now(), 'commit' => $sha];
            } catch (SiteAgentError $e) {
                $this->note($e->getMessage());
            }
        }
        $this->state['pending'] = false;
        $this->resetTurn();
    }

    private function resetTurn()
    {
        $this->state['draft'] = [];
        $this->state['seen'] = [];
        $this->state['base'] = null;
        $this->state['steps'] = 0;
        $this->tree = null;
    }

    private function note($text)
    {
        $this->state['log'][] = ['role' => 'note', 'text' => $text, 'at' => $this->now()];
    }

    private function activity($text)
    {
        $this->state['log'][] = ['role' => 'activity', 'text' => $text, 'at' => $this->now()];
    }

    private function stale()
    {
        $t = $this->state['running_since'];
        return $t !== null && $this->now() - $t > self::STALE_SECONDS;
    }

    private function now()
    {
        return $this->cfg['now'] ? call_user_func($this->cfg['now']) : time();
    }

    private function load()
    {
        $s = is_file($this->file) ? json_decode((string)file_get_contents($this->file), true) : null;
        $this->state = is_array($s) ? $s + self::blank() : self::blank();
    }

    private function save()
    {
        $tmp = $this->file . '.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($this->state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        chmod($tmp, 0600);
        rename($tmp, $this->file);
    }

    private function withLock(callable $fn)
    {
        $lock = fopen($this->file . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new SiteAgentError('Still working on the last request.');
        try {
            return $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
