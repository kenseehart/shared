<?php
// The two keys of a site's agent, typed on the site by the person they belong to and kept outside every web root:
//   the Anthropic key    one for all sites of the hosting account: <account>/.siteauth/siteagent/anthropic.json
//   the GitHub token     this site's own, for its repo alone: <state_dir>/webdev/github.json
// Neither is in a repo, a deploy or a chat, and no page shows one again.

final class SiteAgentKeys
{
    const LOW_DAYS = 30;

    private $cfg;

    /** $cfg: repo ("owner/name"), other_repo (a private one that the token must not open), site_name, state_dir, account_dir; for tests: github_api, anthropic_api. */
    public function __construct(array $cfg)
    {
        $this->cfg = $cfg + ['github_api' => 'https://api.github.com', 'anthropic_api' => 'https://api.anthropic.com'];
    }

    private function anthropicFile() { return $this->cfg['account_dir'] . '/.siteauth/siteagent/anthropic.json'; }
    private function githubFile() { return $this->cfg['state_dir'] . '/github.json'; }

    /** As SiteAgent takes them; '' for one that isn't there. */
    public function secrets()
    {
        return ['anthropic_api_key' => (string)($this->anthropic()['api_key'] ?? ''), 'github_token' => (string)($this->github()['github_token'] ?? '')];
    }

    /** What is kept, [] when there is none: github_token, expires (a time, or null when it doesn't), by, at. */
    public function github() { return self::read($this->githubFile()); }

    /** What is kept, [] when there is none: api_key, by, at. */
    public function anthropic() { return self::read($this->anthropicFile()); }

    /** Days until the GitHub token stops working; null when it doesn't expire or there is none. */
    public function daysLeft()
    {
        $e = $this->github()['expires'] ?? null;
        return $e === null ? null : (int)floor(($e - time()) / 86400);
    }

    /** A line for the agent's page when the token is about to stop, or has; else null. */
    public function warning()
    {
        $left = $this->daysLeft();
        if ($left === null || $left >= self::LOW_DAYS) return null;
        return ($left < 0 ? 'The GitHub token has expired, so nothing can be changed.' : "The GitHub token stops working in $left days.") . ' A new one goes in under Settings.';
    }

    /** GitHub's form for the token, with everything filled in that a link can fill in. */
    public function newTokenUrl()
    {
        list($owner) = explode('/', $this->cfg['repo']);
        return 'https://github.com/settings/personal-access-tokens/new?' . http_build_query([
            'name' => $this->cfg['site_name'] . ' website agent', 'description' => "Lets the website agent change {$this->cfg['repo']}",
            'target_name' => $owner, 'expires_in' => 'none', 'contents' => 'write']);
    }

    /** Checks an Anthropic key for the agent's model (that costs nothing) and keeps it; returns why not, or null. */
    public function keepAnthropic($key, $model, $by)
    {
        $key = trim((string)$key);
        if (!preg_match('/^sk-ant-[A-Za-z0-9_-]{20,300}$/D', $key)) return 'That is not an Anthropic API key (it starts with sk-ant-).';
        list($status) = self::ask($this->cfg['anthropic_api'] . '/v1/models/' . rawurlencode($model), ["x-api-key: $key", 'anthropic-version: 2023-06-01']);
        if ($status === 401) return 'Anthropic refused this key.';
        if ($status === 403 || $status === 404) return "This key can't use the agent's model, $model.";
        if ($status !== 200) return "Anthropic couldn't check it just now (HTTP $status).";
        self::write($this->anthropicFile(), ['api_key' => $key, 'by' => $by, 'at' => time()]);
        return null;
    }

    /** Checks a token against GitHub and keeps it; returns why not, or null. */
    public function keepGithub($token, $by)
    {
        $token = trim((string)$token);
        $repo = explode('/', $this->cfg['repo'])[1];
        if (preg_match('/^gh[a-z]_/', $token)) return 'That is a classic token, which opens all your repositories. Make a fine-grained one with the link below.';
        if (!preg_match('/^github_pat_[A-Za-z0-9_]{20,300}$/D', $token)) return 'That is not a GitHub token (it starts with github_pat_).';
        // Writing a file's content that no commit uses changes nothing, and only a token that may change files can do it.
        list($status, $expires) = $this->askGithub($token, '/repos/' . $this->cfg['repo'] . '/git/blobs', ['content' => "token check\n"]);
        if ($status === 401) return 'GitHub refused this token.';
        if ($status === 403 || $status === 404) return "This token can't change files in $repo. On GitHub it needs the repository $repo, and Contents: Read and write.";
        if ($status !== 201) return "GitHub couldn't check it just now (HTTP $status).";
        list($status) = $this->askGithub($token, '/repos/' . $this->cfg['other_repo']);
        if ($status === 200) return "This token opens your other repositories too. On GitHub, choose Only select repositories, and $repo alone.";
        if ($status !== 404 && $status !== 403) return "GitHub couldn't check it just now (HTTP $status).";
        self::write($this->githubFile(), ['github_token' => $token, 'expires' => $expires, 'by' => $by, 'at' => time()]);
        return null;
    }

    public function forgetAnthropic() { self::delete($this->anthropicFile()); }
    public function forgetGithub() { self::delete($this->githubFile()); }

    private function askGithub($token, $path, $body = null)
    {
        return self::ask($this->cfg['github_api'] . $path, ['Accept: application/vnd.github+json', "Authorization: Bearer $token", 'X-GitHub-Api-Version: 2022-11-28', 'Content-Type: application/json'], $body);
    }

    /** [HTTP status (0: no answer), when a GitHub token expires or null]: a GET, or a POST of $body. */
    private static function ask($url, array $headers, $body = null)
    {
        $expires = null;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'siteagent', CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$expires) {
                if (preg_match('/^github-authentication-token-expiration:\s*(.+)$/i', trim($line), $m)) $expires = (new DateTime($m[1]))->getTimestamp();
                return strlen($line);
            }]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        if (curl_exec($ch) === false) error_log('SiteAgentKeys: ' . parse_url($url, PHP_URL_HOST) . ' could not be reached: ' . curl_error($ch));
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, $expires];
    }

    /** A file that is there and can't be read is an error, never "no key". */
    private static function read($file)
    {
        if (!is_file($file)) return [];
        $d = json_decode((string)file_get_contents($file), true);
        if (!is_array($d)) throw new SiteAgentError(basename($file) . " can't be read.");
        return $d;
    }

    private static function write($file, array $d)
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new SiteAgentError("cannot create $dir");
        $new = $file . '.' . bin2hex(random_bytes(4));
        $text = json_encode($d);
        $old = umask(0077);
        $ok = file_put_contents($new, $text) === strlen($text) && rename($new, $file);
        umask($old);
        if (!$ok) { @unlink($new); throw new SiteAgentError(basename($file) . " can't be written."); }
    }

    private static function delete($file)
    {
        if (is_file($file) && !unlink($file)) throw new SiteAgentError(basename($file) . " can't be deleted.");
    }
}
