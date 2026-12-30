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

- **Pictures** (Ken, 2026-12-30: admins add content). The page makes one smaller (1600 pixels at most) and sends
  it with the request; Claude sees it, and it is published in `/images/`.
- **Published changes**: everybody's, with who asked and when, whether the live site has it yet (`deployed` in the
  config: the commit the site was built from), and Undo, which puts the files back as one more commit, unless one
  of them was changed again since.
- **What it costs** is counted per month (`ledger-YYYY-MM.json` in the state folder). `month_usd` stops it for the
  month before a call that could pass it; without that only the API key's own limit does.

## Secrets

An Anthropic API key and a fine-grained GitHub token (Contents read and write on the site's repo only), as the
config's `secrets`: `{anthropic_api_key, github_token}`, or as `secrets_file`, a JSON file with the two, outside the
web root (mode 600). Until both are there the page says it is not set up. A push made with the token runs the
deploy like any other push to the branch. On centerfortheholylight.org an admin types them on the site
(`site/webdev/Keys.php` in kenseehart/daime).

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
