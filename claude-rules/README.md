# Shared Claude Code rules

Rules files for topics that apply to every one of Ken's projects. Claude Code loads `*.md` from
`~/.claude/rules/` (every project on that machine) and from a repo's own `.claude/rules/`. A file with a
`paths:` front-matter list loads only when Claude reads a matching file; one without loads every session,
so keep those short.

| File | Loads | Topic |
|---|---|---|
| `git-branches.md` | always (git work has no file path to key on) | branch policy: trunk, `wip/` names, merge within 2 days, daily sweep |

How projects pick them up:

- **On a machine of Ken's** (local Claude Code): `mkdir -p ~/.claude/rules && ln -sf ~/ws/shared/claude-rules/*.md ~/.claude/rules/`
  (README.md is linked too and is harmless; remove it if you like). `git pull` here updates them.
- **Cloud sessions** see only the repo they clone, so a repo that agents work on in the cloud needs a copy
  in its own `.claude/rules/`. Copy from here; this folder is the one to edit.
