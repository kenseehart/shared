# Shared Claude Code rules

Rules files for topics that apply to every one of Ken's projects. Claude Code loads `*.md` from
`~/.claude/rules/` (every project on that machine) and from a repo's own `.claude/rules/`. A file with a
`paths:` front-matter list loads only when Claude reads a matching file; one without loads every session,
so keep those short. Project-specific topics go in each repo's own `.claude/rules/` with `paths:`.

| File | Loads | Topic |
|---|---|---|
| `git-branches.md` | always (git work has no file path to key on) | branch policy: trunk, `wip/` names, merge within 2 days, daily sweep |
| `cyberpower-queue.md` | always (a pointer, ~400 B; queue work has no file path to key on) | read `queue/RULES.md` in kenseehart/host before touching the cyberpower queue |
| `event-poke.md` | when a watcher, alert or poke file is touched | wake Duet from outside: fire a no-schedule routine with a payload |
| `deploy-policy.md` | when a site's `host.yaml`, deploy workflow or `site/` is touched | stage from main, live by `deploy-*` tag release, rollback, the shared action |

How projects pick them up:

- **On a machine of Ken's** (local Claude Code): `mkdir -p ~/.claude/rules && ln -sf ~/ws/shared/claude-rules/*.md ~/.claude/rules/`
  (README.md is linked too and is harmless; remove it if you like). `git pull` here updates them.
- **Every repo** (what cloud sessions see): kenseehart/host `tools/rules-sync` copies these files into each
  listed repo's `.claude/rules/` once a day on the cyberpower queue, marked as generated. Edit them only here.
