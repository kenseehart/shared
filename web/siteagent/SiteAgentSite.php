<?php
// /webdev/ of a site with a test site (claude-rules/deploy-policy.md): main deploys stage.<domain>, a deploy-* tag the live site.
// The site's own webdev/index.php is its settings and nothing else:
//
//   require __DIR__ . '/../auth/boot.php';
//   require __DIR__ . '/lib/SiteAgentSite.php';
//   SiteAgentSite::handle([...]);
//
// The agent works on the test site only. There, everyone with site.publish asks for changes and publishes them; the live site's
// /webdev/ just leads there. The keys go in at /webdev/?setup, for the people in keys_by alone.

if (PHP_VERSION_ID < 80100) {
    http_response_code(503);
    exit('The website agent needs PHP 8.1 or newer; this site runs PHP ' . PHP_VERSION . '.');
}
require_once __DIR__ . '/SiteAgent.php';
require_once __DIR__ . '/SiteAgentKeys.php';
require_once __DIR__ . '/SiteAgentPage.php';

final class SiteAgentSite
{
    /**
     * $cfg: repo ("owner/name"), other_repo (a private repo that the GitHub token must not open), month_usd (what everybody
     * together may spend here a month), keys_by (main addresses of who sees and sets the keys), publish (['open' => bool,
     * 'why' => what to say while it isn't, 'ask' => who helps when it can't be done here]; the workflow's content-releases must agree). Optional: site_dir ('site'),
     * protected (['auth', 'webdev']), notes, people, off_limits, example, home ([address, label]), model; for tests: client, github, github_api, anthropic_api.
     * The site's name and domain are the sign-in's.
     */
    public static function handle(array $cfg)
    {
        foreach (['repo', 'other_repo', 'month_usd', 'keys_by', 'publish'] as $k) {
            if (empty($cfg[$k])) throw new SiteAgentError("SiteAgentSite config needs $k");
        }
        $domain = SiteAuth::config('domain');
        $stage = "stage.$domain";
        if (SiteAuth::siteHost() !== $stage) {
            header('Cache-Control: no-store');
            header("Location: https://$stage/webdev/", true, 302);
            return;
        }
        $user = SiteAuth::requirePrivilege(SiteAgentPage::PRIVILEGE);
        $account = dirname(dirname(SiteAuth::homeDir()));       // stage's home is <account>/stage/<domain>
        $state = SiteAuth::config('state_dir') . '/webdev';
        $keys = new SiteAgentKeys(array_intersect_key($cfg, ['repo' => 1, 'other_repo' => 1, 'github_api' => 1, 'anthropic_api' => 1])
            + ['site_name' => SiteAuth::config('site_name'), 'state_dir' => $state, 'account_dir' => $account]);
        $secrets = $keys->secrets();
        $mine = in_array($user['email'], $cfg['keys_by'], true);
        if (!isset($_GET['api']) && $mine && (isset($_GET['setup']) || in_array('', $secrets, true))) {
            self::setup($cfg, $keys, $user['email'], $state);
            return;
        }
        require __DIR__ . '/vendor/autoload.php';
        SiteAgentPage::handle(array_intersect_key($cfg, ['repo' => 1, 'month_usd' => 1, 'protected' => 1, 'notes' => 1, 'people' => 1, 'off_limits' => 1, 'example' => 1, 'home' => 1, 'model' => 1, 'client' => 1, 'github' => 1]) + [
            'site_name' => SiteAuth::config('site_name'),
            'domain' => $stage,
            'branch' => 'main',
            'site_dir' => $cfg['site_dir'] ?? 'site',
            'state_dir' => $state,
            'secrets' => $secrets,
            'protected' => ['auth', 'webdev'],
            'off_limits' => 'the sign-in or this assistant',
            'people' => 'the site\'s owner or anyone else',
            'example' => '"Add a page about my work, with a link to it on the home page" or "Put this picture under the heading".',
            'deployed' => function () { return self::built(__DIR__ . '/built.json'); },
            'live' => $cfg['publish'] + ['domain' => $domain, 'commit' => function () use ($account, $domain) { return self::built("$account/$domain/webdev/lib/built.json"); }],
            'setup' => $mine ? '/webdev/?setup' : null,
            'warning' => $keys->warning(),
        ]);
    }

    /** The commit a site was built from: its deploy writes the file (install/action.yml). Null when it isn't there. */
    private static function built($file)
    {
        if (!is_file($file)) return null;
        $d = json_decode((string)file_get_contents($file), true);
        if (!is_array($d) || !preg_match('/^[0-9a-f]{40}$/D', (string)($d['commit'] ?? ''))) throw new SiteAgentError("$file can't be read.");
        return $d['commit'];
    }

    /** /webdev/?setup: the two keys. */
    private static function setup(array $cfg, SiteAgentKeys $keys, $by, $state)
    {
        $h = function ($s) { return SiteAuth::h($s); };
        $say = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!SiteAuth::csrfOk()) {
                $say = 'This page was open too long. Nothing was changed; try again.';
                http_response_code(403);
            } else {
                $do = (string)($_POST['do'] ?? '');
                $typed = is_string($_POST['key'] ?? null) ? $_POST['key'] : '';
                try {
                    if ($do === 'anthropic' || $do === 'github') {
                        $why = $do === 'anthropic' ? $keys->keepAnthropic($typed, $cfg['model'] ?? SiteAgent::MODEL, $by) : $keys->keepGithub($typed, $by);
                        $say = $why === null ? 'It works and is kept.' : "$why Nothing was changed.";
                    } elseif ($do === 'forget-anthropic' || $do === 'forget-github') {
                        $do === 'forget-anthropic' ? $keys->forgetAnthropic() : $keys->forgetGithub();
                        $say = 'Deleted here. To end it for good, delete it at ' . ($do === 'forget-anthropic' ? 'Anthropic' : 'GitHub') . ' too.';
                    }
                } catch (SiteAgentError $e) {
                    $say = 'It failed: ' . $e->getMessage();
                    http_response_code(500);
                }
            }
        }
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        $csrf = '<input type="hidden" name="csrf" value="' . $h(SiteAuth::csrfToken()) . '">';
        $form = function ($do, $label, $have) use ($csrf) {
            return '<form method="post" action="/webdev/?setup" autocomplete="off">' . $csrf . '<label>' . ($have ? 'Another one' : $label) . '<input type="password" name="key" required autocomplete="off" spellcheck="false"></label>'
                . '<button name="do" value="' . $do . '">Check and keep it</button></form>'
                . ($have ? '<form method="post" action="/webdev/?setup">' . $csrf . '<button class="quiet" name="do" value="forget-' . $do . '">Delete it</button></form>' : '');
        };
        $s = $keys->secrets();
        $anthropic = $s['anthropic_api_key'] !== '';
        $github = $s['github_token'] !== '';
        $left = $keys->daysLeft();
        $repo = explode('/', $cfg['repo'])[1];
        $body = $say !== null ? '<p class="msg" role="status"><b>' . $h($say) . '</b></p>' : '';
        $body .= $anthropic && $github ? '<p>Both keys are in place. <a href="/webdev/">Ask for a change</a></p>' : '<p>The agent that changes this website needs two keys. Only you see this page.</p>';
        $body .= '<h2>Anthropic key</h2><p>' . ($anthropic ? 'In place.' : 'Not there yet.') . ' One key serves the agents of all your sites that use this page. <a href="https://platform.claude.com/settings/keys" target="_blank" rel="noopener">Make one at Anthropic</a>.</p>' . $form('anthropic', 'Paste the key', $anthropic);
        $body .= '<h2>GitHub token</h2><p>' . ($github ? 'In place. ' . ($left === null ? 'It doesn’t expire.' : ($left < 0 ? '<b>It has expired.</b>' : "It works for $left more days.")) : 'Not there yet.') . '</p>'
            . '<ol class="keys"><li><a href="' . $h($keys->newTokenUrl()) . '" target="_blank" rel="noopener">Open GitHub’s form</a>. The name, the permission and “No expiration” are filled in.</li>'
            . '<li>Under <b>Repository access</b>, choose <b>Only select repositories</b> and pick <b>' . $h($repo) . '</b>.</li>'
            . '<li>Press <b>Generate token</b>, copy it and paste it here.</li></ol>' . $form('github', 'Paste the token', $github);
        $l = is_file($f = "$state/ledger-" . gmdate('Y-m') . '.json') ? json_decode((string)file_get_contents($f), true) : ['usd' => 0, 'requests' => 0];
        if (!is_array($l)) throw new SiteAgentError("$f can't be read.");
        $body .= sprintf('<h2>This month</h2><p>$%.2f of $%.0f, for %d requests. At the limit it stops until the next month.</p>', $l['usd'], $cfg['month_usd'], $l['requests']);
        SiteAuth::page('Website agent', $body);
    }
}
