# siteagent: the webdev Claude agent

*Ken, 2026-11-30: "role `webdev` should have access to a claude agent to
modify the site based simply on prompting", with a menu item to open it, using
his API tokens and the repo access it needs.*

People with the `site.publish` privilege (`webdev`, `sysadmin`) open
`/webdev/` from the signed-in badge's menu and ask for changes in plain words.
Claude (Opus 5.5, through the official Anthropic PHP SDK) reads and edits the
site's files in its GitHub repo. When it finishes a request, all of that
request's edits become **one commit** on the site's branch, and the site's own
deploy puts it live.

- **Limits.** Only text files under the site folder; never PHP, `.htaccess`,
  dotfiles, or the `auth/`, `hinarios/` and `webdev/` folders (so the agent
  can't change who may sign in or what is gated). Files over 300 KB are left
  alone.
- **Safe publishing.** If someone else changed one of the same files while
  Claude worked, nothing is published and the person is told; changes to
  other files are kept.
- **One model call per request.** The page repeats `?api=step` until the turn
  is done, so no request runs long on shared hosting. Each person's
  conversation is a JSON file beside siteauth's state, outside the web root.
- Refusals use the server-side fallback (`fallbacks: "default"`).

## Secrets

The agent reads one JSON file outside the web root,
`~/.siteauth/<domain>/agent.json` on the server (mode 600):

```json
{"anthropic_api_key": "...", "github_token": "..."}
```

The site's deploy writes it from two repository secrets, `ANTHROPIC_API_KEY`
and `SITE_AGENT_GITHUB_TOKEN` (a fine-grained token with Contents read and
write on the site's repo only). Until both exist the page says it is not set
up. A push made with that token runs the deploy like any other push to the
branch.

## Using it on a site

```
site/webdev/index.php        version check, then SiteAgentPage::handle([...site config...])
site/webdev/lib/             SiteAgent.php, SiteAgentPage.php, composer.json/.lock and vendor/,
                             copied and installed by the deploy; denied by .htaccess
```

## Tests

```bash
cd web/siteagent && composer install && php tests/siteagent_test.php
```

No network: Claude is a queue of canned replies and GitHub an in-memory repo.
