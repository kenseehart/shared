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

## A site with a test site: the Publish button

Ken, 2027-01-01: "a publish button that only shows up on the staging site". Where main deploys
`stage.<domain>` and a `deploy-*` tag the live site (`claude-rules/deploy-policy.md`), the agent works on the test
site only, and its edits reach the live site by the button.

- **What it sends:** the files changed on this page, as the test site has them, as one commit on top of the version
  that is live, tagged `deploy-*`. Nothing else that waits on main goes along, code above all.
- **When it refuses**, saying why: a file that someone else changed on main too; a page that uses a style, script or
  file which isn't live; another release on its way; a live site that doesn't say which version it is. Releasing main
  the usual way settles each of these, and carries the agent's edits along, since they are on main.
- **The deploy checks it again** (`content_release()` in `web/site-deploy`): only files of the site, no PHP or
  dotfiles, each byte for byte as a passed stage deploy had it.
- **Three locks, all shut until the site's owner says so:** `publish.open` in `webdev/index.php` (the button and the
  server), `content-releases` in the Deploy workflow (the deploy), and `live` of `install` (the live site says its
  version only then). After opening them, one ordinary release, and the button works.

## Secrets

An Anthropic API key and a fine-grained GitHub token (Contents read and write on the site's repo only), as the
config's `secrets`: `{anthropic_api_key, github_token}`, or as `secrets_file`, a JSON file with the two, outside the
web root (mode 600). Until both are there the page says it is not set up. A push made with the token runs the
deploy like any other push to the branch. On centerfortheholylight.org an admin types them on the site
(`site/webdev/Keys.php` in kenseehart/daime).

`SiteAgentKeys.php` is that page for every other site, at `/webdev/?setup`, for the people in `keys_by` alone. Both keys
are checked before they are kept: the Anthropic key is one for all sites of the hosting account
(`~/.siteauth/siteagent/`), the GitHub token each site's own.

## Using it on a site

With a test site (seehart.com, alonsoconcierge.com), the site holds its settings and nothing else:

```
site/webdev/index.php        auth/boot.php, lib/SiteAgentSite.php, SiteAgentSite::handle([...settings...])
.github/workflows/deploy.yml uses: kenseehart/shared/web/siteagent/install@<commit>, which fills webdev/lib/
                             and tries the page with the site's own settings (after the sign-in is in place)
```

and its line in `web/siteauth/roles.json` lists `site.chat`, `site.preview` and `site.publish`. Without one
(centerfortheholylight.org, live on every push), as it was:

```
site/webdev/index.php        version check, then SiteAgentPage::handle([...site config...])
site/webdev/lib/             SiteAgent.php, SiteAgentPage.php, composer.json/.lock and vendor/,
                             copied and installed by the deploy; denied by .htaccess
```

## Tests

```bash
cd web/siteagent && composer install && php tests/siteagent_test.php
php tests/site_test.php      # a site with a test site, over HTTP with the real sign-in
```

No network: Claude is a queue of canned replies and GitHub an in-memory repo.
