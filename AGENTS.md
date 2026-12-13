# Agent onboarding — shared resources

Read this when adding **cross-project UI**, **MCP boilerplate**, or **new project scaffolding**.

## What this repo is

Single home for assets reused across Ken's projects under `/home/ken`:

- **Web**: zero-build static components (no npm required for consumers)
- **Templates**: `AGENTS.md` and Cursor rule starters
- **MCP**: FastMCP starter for new tool servers; shared GitHub MCP install

Path: **`/home/ken/ws/shared`**

## Chat widget (`web/chat/`)

Claude-inspired chat UI extracted and modernized from the legacy agi.green Vue frontend.

| File | Role |
|------|------|
| `agi-chat.css` | Warm light theme, user/assistant bubbles, sticky input |
| `agi-chat.js` | `AgiChat` class — append messages, typing indicator, markdown via marked.js CDN |
| `demo.html` | Standalone preview with mock responses |

**Integrate** by linking CSS/JS from your site's static dir, or copy the two files into a project. Wire `onSend` to your backend (FastAPI, aiohttp, MCP bridge, etc.).

Do **not** pull in Vue, RabbitMQ, or Docker from agi.green for new sites.

## Templates (`templates/`)

| File | Use |
|------|-----|
| `AGENTS.project.md` | Starter agent doc — copy to `<project>/AGENTS.md` |
| `project.mdc` | Cursor rule — copy to `<project>/.cursor/rules/<name>.mdc` |

## Claude Code rules (`claude-rules/`)

Rules files for topics every project shares (start: `git-branches.md`, the branch policy). Edit them here;
`claude-rules/README.md` says how a machine or a repo picks them up.

## MCP (`mcp/`)

| Path | Role |
|------|------|
| `starter_server.py` | FastMCP boilerplate for **project-specific** tool servers |
| `src/ken_mcp/` | Shared `PersonalAuthProvider` for Claude.ai OAuth MCP connectors |
| `github/` | Shared **GitHub MCP** install for all projects (issues, PRs, repos) |

## Job progress (`jobprogress/`)

One line format for long jobs, read live by the cyberpower queue (kenseehart/host `queue/`): the marker
`@progress` or `@checkpoint`, a space, one JSON object, on its own line in the job's output. Standard
library only.

```python
from jobprogress import Progress, setup_logging
log = setup_logging()                       # '<local ISO time> <message>' on stdout
p = Progress(total=112, unit="step", phase="train", phase_i=2, phase_n=3)
p.update(step)                              # a line at most every 30 s or each 1%; same done = heartbeat
p.checkpoint("work/ft-step090.pt")          # what a restart could resume from
```

Shell: `python -m jobprogress emit --done 3 --total 8 --unit file`; read: `python -m jobprogress show log.txt`.
Reader API: `parse_line`, `LogFollower(path).poll()`, `scan`, `latest`. No fallbacks: a malformed marker
line raises `ProgressFormatError` (the follower collects them in `.errors`); `done` going backward raises.

Use: host by editable path (`../shared/jobprogress`); other repos (Y) by a pinned git requirement,
`jobprogress @ git+https://github.com/kenseehart/shared@<commit>#subdirectory=jobprogress`.
Tests: `python3 -m unittest discover -s jobprogress/tests`.

## CLI (`cmdline/`)

Decorator-driven argparse framework. Declare commands with `@cmd` on functions; `optarg()` for flags.

```python
from cmdline import cmd, create_parser, optarg, run_cli, cmds
```

Install in a project via editable path: `cmdline = { path = "../shared/cmdline", editable = true }`.

See workspace rule **`cli-development`** (`.cursor/rules/cli-development.mdc`).

`commandline.py` at repo root is a deprecated shim — import `cmdline` directly.

### GitHub MCP (shared)

One server for the whole workspace — configured in `/home/ken/ws/.cursor/mcp.json`:

```bash
cp shared/mcp/github/env.example ~/.config/ken/github-mcp.env
# set GITHUB_PERSONAL_ACCESS_TOKEN, then:
shared/mcp/github/install.sh
```

See `mcp/github/README.md` for PAT scopes and troubleshooting.

### FastMCP starter

Minimal server for new project tools. Pattern matches `nfnc` and `tesla`:

```bash
cd /home/ken/ws/<project> && uv run python /home/ken/ws/shared/mcp/starter_server.py
```

Register in `/home/ken/ws/.cursor/mcp.json` when the project grows its own server module.

## agi.green verdict

**Keep the repo as reference; do not build new work on the full stack.**

| Keep | Discard for new work |
|------|----------------------|
| Chat UX patterns (message layout, input bar) | RabbitMQ requirement |
| Python-first / backend-driven app idea | Vue + Vite build chain |
| Markdown-in-chat concept | Docker-first deployment |
| Protocol handler architecture (as reference) | Vueform dependency |

**Migration path**: use `shared/web/chat/` for UI; FastMCP + uv for tools; static HTML or a thin Python HTTP handler for backends. Revisit agi.green's `Dispatcher` pattern only if you need multi-protocol event-driven apps (email + chat + timers).

## Deploy notes

Static assets deploy to [my.hosting.com](https://my.hosting.com/) docroots via the **`host`** platform (`/home/ken/ws/host`). No build step for `web/chat/`.

- Scaffold: `host mkweb "Site" --domain example.com`
- Manifest: `host.yaml` in each consumer repo
- MCP OAuth: `ken-mcp` package (`shared/mcp`) — `PersonalAuthProvider` for Claude.ai connectors
