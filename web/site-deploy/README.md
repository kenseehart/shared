# site-deploy

The one deploy for every one of Ken's web sites (Ken, 2026-12-13): stage from main, live from a
`deploy-*` tag, by rsync to A2 with a per-site, per-tier rrsync-confined key. The policy for
sessions is `claude-rules/deploy-policy.md`; the design and the risks it guards against are in the
"Unified website deploy policy" doc (Dec 13).

| Piece | What it is |
|---|---|
| `plan/action.yml` | first step after checkout: stage or live, and for release/preview/rollback checks out the commit |
| `action.yml` | the deploy: confinement check, dry run and mass-delete guard, rsync, origin check, purge, stage status |
| `site_deploy.py` | both, in Python (the docstring is the reference) |
| `workflow-template.yml` | a site's `.github/workflows/deploy.yml`: copy it, pin `SHARED_SHA`, add build steps |
| `test_site_deploy.py` | `python3 -m pytest web/site-deploy` (rsync, git, PyYAML) |

On A2 (set up by kenseehart/host's Sites workflow, steps `cpanel`, `stage`, `secrets`):

| Tier | Name | Key's root | Docroot | Secret |
|---|---|---|---|---|
| live | `<domain>` | `~/<domain>` | `~/<domain>` | `SSH_PRIVATE_KEY` |
| stage | `stage.<domain>` | `~/stage/<domain>` | `~/stage/<domain>/public` | `STAGE_SSH_PRIVATE_KEY` |

A PHP site keeps its data beside its docroot (siteauth's `.siteauth/`), so stage's data is its own
copy under `~/stage/<domain>`. siteauth answers to `stage.<domain>` there (passkeys and the Google
redirect; the Google client needs `https://stage.<domain>/auth/google.php` as a redirect URI).

Proxied sites (Cloudflare) need the `CLOUDFLARE_PURGE_TOKEN` secret for live deploys (Zone > Cache
Purge). A failed purge fails the run.

`content-releases: 'true'` also lets a `deploy-*` tag go live that isn't on main, when it is what the site's own agent
published (`web/siteagent`): the live version plus files exactly as stage has them, never code. Default off.
