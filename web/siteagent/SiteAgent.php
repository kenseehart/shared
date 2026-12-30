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
// What was published (with what it takes to undo it) and what the calls cost
// are kept beside them, for everybody together.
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
    const IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    const MAX_IMAGE_BYTES = 3000000;
    const MAX_IMAGES = 8;            // attached to one request
    const MAX_TOKENS = 16000;
    // USD per million tokens (Anthropic's list, 2026-12); a model that isn't listed (a refusal's fallback) counts as the dearest here
    const PRICES = ['claude-opus-5-5' => ['in' => 4.0, 'out' => 20.0, 'write' => 5.0, 'read' => 0.20], '' => ['in' => 5.0, 'out' => 25.0, 'write' => 6.25, 'read' => 0.50]];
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
     * touch), notes (more about this site, for the system prompt), month_usd
     * (what everybody together may spend a month; no limit when absent), deployed
     * (callable: ?string, the commit the live site was built from; without it
     * nothing is said of what is live), model, effort, client (an Anthropic\Client), github (callable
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
            'notes' => '',
            'month_usd' => null,
            'deployed' => null,
        ];
        foreach (['site_name', 'domain', 'repo', 'site_dir', 'email', 'state_dir'] as $k) {
            if (empty($cfg[$k])) throw new SiteAgentError("SiteAgent config needs $k");
        }
        $cfg['site_dir'] = trim($cfg['site_dir'], '/');
        if ($cfg['notes'] !== '') $cfg['notes'] = rtrim($cfg['notes']) . "\n";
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
            'pictures' => array_map(function ($p) { return $p['name']; }, $this->state['pictures']),
        ];
    }

    /** Keeps a picture for the next request, which publishes it unless Claude takes it out. Returns the view. */
    public function picture($name, $bytes)
    {
        $size = strlen($bytes) <= self::MAX_IMAGE_BYTES ? @getimagesizefromstring($bytes) : false;
        if (strlen($bytes) > self::MAX_IMAGE_BYTES) throw new SiteAgentError('That picture is too large.');
        if (!$size || !isset(self::IMAGES[$size['mime']])) throw new SiteAgentError('That is not a picture this page can use (JPEG, PNG, WebP or GIF).');
        $this->withLock(function () use ($name, $bytes, $size) {
            $this->load();
            if ($this->state['pending'] && !$this->stale()) throw new SiteAgentError('Still working on the last request.');
            if (count($this->state['pictures']) >= self::MAX_IMAGES) throw new SiteAgentError('That is the most pictures one request can take.');
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo((string)$name, PATHINFO_FILENAME))), '-');
            $this->state['pictures'][] = ['name' => (substr($slug, 0, 40) ?: 'picture') . '.' . self::IMAGES[$size['mime']], 'type' => $size['mime'],
                                          'width' => $size[0], 'height' => $size[1], 'data' => base64_encode($bytes)];
            $this->save();
        });
        return $this->view();
    }

    /** Takes back the pictures waiting for the next request. */
    public function noPictures()
    {
        $this->withLock(function () {
            $this->load();
            $this->state['pictures'] = [];
            $this->save();
        });
        return $this->view();
    }

    /** The waiting pictures as this turn's new files, and as Claude is given them. */
    private function takePictures()
    {
        $content = [];
        $files = $this->state['pictures'] ? $this->files() : [];
        foreach ($this->state['pictures'] as $p) {
            $rel = 'images/' . $p['name'];
            for ($n = 2; isset($files[$rel]) || isset($this->state['draft'][$rel]); $n++) $rel = 'images/' . preg_replace('/(\.\w+)$/', "-$n$1", $p['name']);
            $this->state['seen'][$rel] = null;
            $this->state['draft'][$rel] = ['data' => $p['data']];
            $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $p['type'], 'data' => $p['data']]];
            $content[] = ['type' => 'text', 'text' => "(The picture above is attached to this request, as /$rel, {$p['width']} by {$p['height']} pixels.)"];
        }
        $this->state['pictures'] = [];
        return $content;
    }

    public function send($text)
    {
        $text = trim((string)$text);
        if ($text === '') throw new SiteAgentError('Type a request first.');
        if (mb_strlen($text) > self::MAX_REQUEST_CHARS) throw new SiteAgentError('That request is too long.');
        if (!$this->ready()) throw new SiteAgentError('The agent is not set up yet.');
        if (($full = $this->overLimit(0)) !== null) throw new SiteAgentError($full);
        $this->withLock(function () use ($text) {
            $this->load();
            if ($this->state['pending'] && !$this->stale()) throw new SiteAgentError('Still working on the last request.');
            $this->state['draft'] = [];
            $this->resetTurn();
            $names = array_map(function ($p) { return $p['name']; }, $this->state['pictures']);
            $pictures = $this->takePictures();
            $this->state['messages'][] = ['role' => 'user', 'content' => $pictures ? array_merge($pictures, [['type' => 'text', 'text' => $text]]) : $text];
            $this->state['log'][] = ['role' => 'user', 'text' => $text . ($names ? "\n\n[" . implode(', ', $names) . ']' : ''), 'at' => $this->now()];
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
- When you add a page, give it the head, style and badge that the others have, and link to it where
  people will look: in the menu on every page, or a simple menu that you add if the site has none.
- A picture the person attached is published with your changes at the path given with it. Use it
  there, sized for the page, with alt text; if you end up not using it, delete it.
- When a page loads a file with a version number, like style.css?v=4, and you change that file,
  raise the number on every page that loads it, or browsers keep the old one.
- If a request is unclear, ask one short question before changing anything.
{$c['notes']}
When you are done, say in a few plain sentences what you changed, or that you changed nothing.
TXT;
    }

    public function tools()
    {
        return [
            ['type' => 'text_editor_20250728', 'name' => self::EDIT_TOOL, 'max_characters' => self::MAX_FILE_BYTES],
            [
                'name' => 'delete_file',
                'description' => "Delete one of the site's text files or pictures. The deletion is published with the rest of this turn's changes.",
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
        $chars = strlen(json_encode(array_map(function ($m) { return is_array($m['content']) ? self::withoutPictures($m['content']) : $m['content']; }, $this->state['messages']))) + 8000;
        $pictures = substr_count(json_encode($this->state['messages']), '"media_type"');
        $most = ($chars / 2 + 5000 * $pictures) * self::PRICES['']['write'] / 1e6 + self::MAX_TOKENS * self::PRICES['']['out'] / 1e6;
        if (($full = $this->overLimit($most)) !== null) return $this->fail("$full Nothing was changed.");
        try {
            $r = $this->client()->beta->messages->create(
                model: $this->cfg['model'],
                maxTokens: self::MAX_TOKENS,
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

        $u = $r->usage;
        $price = self::PRICES[(string)$r->model] ?? self::PRICES[''];
        $cost = ((int)$u->inputTokens * $price['in'] + (int)$u->outputTokens * $price['out']
            + (int)$u->cacheCreationInputTokens * $price['write'] + (int)$u->cacheReadInputTokens * $price['read']) / 1e6;
        $first = $this->state['steps'] === 0;
        $this->ledger(function ($l) use ($cost, $first) {
            $l['usd'] = round($l['usd'] + $cost, 6);
            if ($first) $l['requests']++;
            return $l;
        });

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

    private static function withoutPictures(array $content)
    {
        return array_values(array_filter($content, function ($b) { return ($b['type'] ?? '') !== 'image'; }));
    }

    // ------------------------------------------------------------------
    // The money

    /** This month's ['usd', 'requests'] of everybody together; $change rewrites it. */
    public function ledger(?callable $change = null)
    {
        return $this->shared('ledger-' . gmdate('Y-m', $this->now()), ['usd' => 0.0, 'requests' => 0], $change);
    }

    /** Why a call that can cost $most must not start; null when it may. */
    private function overLimit($most)
    {
        $limit = $this->cfg['month_usd'];
        if ($limit === null || $this->ledger()['usd'] + $most <= $limit) return null;
        return sprintf("This month's \$%.0f for website changes is used up. It starts again on %s.", $limit, gmdate('F j', gmmktime(0, 0, 0, (int)gmdate('n', $this->now()) + 1, 1, (int)gmdate('Y', $this->now()))));
    }

    /** A JSON file of everybody's, read, or rewritten by $change under a lock. One that can't be read is an error, never an empty one. */
    private function shared($name, array $blank, ?callable $change = null)
    {
        $f = rtrim($this->cfg['state_dir'], '/') . "/$name.json";
        $lock = fopen("$f.lock", 'c');
        if (!$lock || !flock($lock, $change ? LOCK_EX : LOCK_SH)) throw new SiteAgentError("$name can't be locked.");
        try {
            $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : $blank;
            if (!is_array($d)) throw new SiteAgentError("$name can't be read.");
            if (!$change) return $d;
            $d = $change($d);
            $text = json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (file_put_contents("$f.new", $text) !== strlen($text) || !chmod("$f.new", 0600) || !rename("$f.new", $f)) throw new SiteAgentError("$name can't be written.");
            return $d;
        } finally {
            fclose($lock);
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
                $rel = $this->readable($this->rel($in['path'] ?? ''));
                if (!in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), self::IMAGES, true)) $this->writable($rel);
                if (!isset($this->files()[$rel])) return ["{$in['path']} does not exist.", true];
                $this->seen($rel);
                if ($this->state['seen'][$rel] === null) unset($this->state['draft'][$rel]);     // new in this turn, so not on the site
                else $this->state['draft'][$rel] = null;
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
        $this->seen($rel);
        $this->state['draft'][$rel] = $text;
    }

    /** Remembers which version of a file this turn started from. */
    private function seen($rel)
    {
        if (array_key_exists($rel, $this->state['seen'])) return;
        $this->files(true);
        $this->state['seen'][$rel] = $this->tree[$rel]['sha'] ?? null;
    }

    /** The file's text in this turn (draft first), or null. */
    private function read($rel)
    {
        if (is_array($this->state['draft'][$rel] ?? null)) throw new SiteAgentError("/$rel is the picture attached to this request.");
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
            else $out[$p] = strlen(is_array($text) ? base64_decode($text['data']) : $text);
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

    /** The name git gives a file with this content. */
    private static function blobSha($bytes) { return sha1('blob ' . strlen($bytes) . "\0" . $bytes); }

    /** One commit with the turn's changes. Returns the commit sha. */
    private function commit()
    {
        $request = preg_replace('/\s+/', ' ', (string)$this->state['request']);
        $files = [];
        $entries = [];
        foreach ($this->state['draft'] as $rel => $text) {
            if ($text === null) $entries[$rel] = ['sha' => null];
            elseif (is_array($text)) {
                list($st, $blob) = $this->gh('POST', '/git/blobs', ['content' => $text['data'], 'encoding' => 'base64']);
                if ($st !== 201) throw new SiteAgentError("Couldn't save the picture /$rel (HTTP $st).");
                $entries[$rel] = ['sha' => $blob['sha']];
            } else $entries[$rel] = ['content' => $text];
            $files[$rel] = ['before' => $this->state['seen'][$rel] ?? null, 'after' => $text === null ? null : (is_array($text) ? $entries[$rel]['sha'] : self::blobSha($text))];
        }
        return $this->publish($entries, $files, $request, $request);
    }

    /**
     * Commits $entries (rel path => what git's tree gets: content, or the sha of a file it has, null to delete), if each file is still
     * as $files says it was ('before'), and remembers the change. Returns the commit sha.
     */
    private function publish(array $entries, array $files, $subject, $request, $undoes = null)
    {
        $head = $this->head();
        // Someone else may have pushed meanwhile: go ahead only if they touched none of these files.
        $now = $this->siteTree($head);
        foreach ($files as $rel => $f) {
            if (($now[$rel]['sha'] ?? null) !== $f['before']) {
                throw new SiteAgentError($undoes !== null ? "/$rel was changed again since, so this can't be undone by itself. Ask for the change you want instead."
                    : "/$rel changed in the repository while I was working, so nothing was published. Ask me again.");
            }
        }
        list($st, $c) = $this->gh('GET', "/git/commits/$head", null);
        if ($st !== 200) throw new SiteAgentError("Couldn't read the repository (HTTP $st).");
        $tree = [];
        foreach ($entries as $rel => $e) $tree[] = ['path' => $this->cfg['site_dir'] . '/' . $rel, 'mode' => '100644', 'type' => 'blob'] + $e;
        list($st, $new) = $this->gh('POST', '/git/trees', ['base_tree' => $c['tree']['sha'], 'tree' => $tree]);
        if ($st !== 201) throw new SiteAgentError("Couldn't save the changes (HTTP $st). The GitHub token may lack write access.");
        $list = implode("\n", array_map(function ($r) use ($files) { return ($files[$r]['after'] === null ? '- deleted ' : '- ') . $r; }, array_keys($files)));
        list($st, $new) = $this->gh('POST', '/git/commits', [
            'message' => 'Webdev agent: ' . (mb_strlen($subject) > 60 ? mb_substr($subject, 0, 59) . '…' : $subject)
                . "\n\nRequested by {$this->cfg['email']} in the {$this->cfg['site_name']} webdev agent.\n\n$list",
            'tree' => $new['sha'],
            'parents' => [$head],
            'author' => ['name' => 'Webdev agent', 'email' => $this->cfg['email']],
        ]);
        if ($st !== 201) throw new SiteAgentError("Couldn't save the changes (HTTP $st).");
        list($st, $_) = $this->gh('PATCH', '/git/refs/heads/' . $this->cfg['branch'], ['sha' => $new['sha'], 'force' => false]);
        if ($st !== 200) throw new SiteAgentError("Couldn't publish the changes (HTTP $st). Someone may have pushed at the same moment; ask me again.");
        $this->shared('changes', [], function ($d) use ($new, $files, $request, $undoes) {
            foreach ($d as $i => $c) if ($c['commit'] === $undoes) $d[$i]['undone'] = $new['sha'];
            $d[] = ['commit' => $new['sha'], 'by' => $this->cfg['email'], 'at' => $this->now(), 'request' => $request, 'files' => $files, 'undoes' => $undoes, 'undone' => null, 'live' => null];
            return array_slice($d, -200);
        });
        return $new['sha'];
    }

    // ------------------------------------------------------------------
    // What was published, by everybody

    /** The newest changes: [commit, by, at, request, files (paths), undoes, undone, live (since when, or null)], newest first. */
    public function changes($n = 20)
    {
        $d = $this->shared('changes', []);
        $deployed = $this->cfg['deployed'] ? call_user_func($this->cfg['deployed']) : null;
        $found = [];
        if ($deployed) {
            foreach (array_slice($d, -$n) as $c) {
                if ($c['live'] !== null || ($c['checked'] ?? null) === $deployed) continue;
                $live = $c['commit'] === $deployed;
                if (!$live) {           // the live site may be built from a later commit, which has this one in it
                    list($st, $cmp) = $this->gh('GET', "/compare/{$c['commit']}...$deployed", null);
                    if ($st !== 200) throw new SiteAgentError("Couldn't ask GitHub what is live (HTTP $st).");
                    $live = in_array($cmp['status'], ['ahead', 'identical'], true);
                }
                $found[$c['commit']] = $live;
            }
        }
        if ($found) {
            $d = $this->shared('changes', [], function ($d) use ($found, $deployed) {
                foreach ($d as $i => $c) {
                    if (!isset($found[$c['commit']])) continue;
                    $d[$i]['checked'] = $deployed;
                    if ($found[$c['commit']]) $d[$i]['live'] = $this->now();
                }
                return $d;
            });
        }
        return array_map(function ($c) {
            return ['files' => array_map(function ($r) { return "/$r"; }, array_keys($c['files']))] + array_diff_key($c, ['checked' => 1]);
        }, array_reverse(array_slice($d, -$n)));
    }

    /** Puts the files of a published change back as they were, as one more change (which can be undone too). */
    public function undo($commit)
    {
        $this->withLock(function () use ($commit) {
            $this->load();
            if ($this->state['pending'] && !$this->stale()) throw new SiteAgentError('Still working on the last request.');
            $c = null;
            foreach ($this->shared('changes', []) as $x) if ($x['commit'] === $commit) $c = $x;
            if (!$c) throw new SiteAgentError('That change is not on the list.');
            if ($c['undone']) throw new SiteAgentError('That change was undone already.');
            $entries = [];
            $files = [];
            foreach ($c['files'] as $rel => $f) {
                $entries[$rel] = ['sha' => $f['before']];
                $files[$rel] = ['before' => $f['after'], 'after' => $f['before']];
            }
            $request = 'Undo: ' . $c['request'];
            $sha = $this->publish($entries, $files, $request, $request, $commit);
            $this->state['log'][] = ['role' => 'note', 'text' => "Undone: {$c['request']}", 'at' => $this->now(), 'commit' => $sha];
            // Claude's next turn must not think that its change still stands
            if ($this->state['messages']) $this->state['messages'][] = ['role' => 'user', 'content' => "(I undid this published change: {$c['request']}. The files " . implode(', ', array_keys($files)) . ' are as they were before it.)'];
            $this->save();
        });
        return $this->view();
    }

    // ------------------------------------------------------------------
    // State

    private static function blank()
    {
        return ['messages' => [], 'log' => [], 'pending' => false, 'steps' => 0, 'request' => '',
                'draft' => [], 'seen' => [], 'base' => null, 'running_since' => null, 'pictures' => []];
    }

    private function finishTurn()
    {
        if ($this->state['draft']) {
            try {
                $sha = $this->commit();
                $names = array_map(function ($r) { return "/$r"; }, array_keys($this->state['draft']));
                $this->state['log'][] = ['role' => 'note', 'text' => 'Published ' . implode(', ', $names) . '. It shows on the site once it is live, below under Published changes.', 'at' => $this->now(), 'commit' => $sha];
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
