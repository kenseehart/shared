# Agent onboarding — shared resources

Read this when adding **cross-project UI**, **MCP boilerplate**, or **new project scaffolding**.

## What this repo is

Single home for assets reused across Ken's projects under `/home/ken`:

- **Web**: zero-build static components (no npm required for consumers)
- **Templates**: `AGENTS.md` and Cursor rule starters
- **MCP**: FastMCP starter for new tool servers; shared GitHub MCP install

Path: **`/home/ken/ws/shared`**

Topic rules live in `.claude/rules/` (Claude Code loads each when its files are touched; other agents:
read the one for your task):

| Area | Rule |
|------|------|
| `web/` (chat widget, siteauth, siteagent), the agi.green verdict, deploy notes | `.claude/rules/web.md` |
| `mcp/` (FastMCP starter, shared GitHub MCP, `ken_mcp` auth) | `.claude/rules/mcp.md` |
| `jobprogress/` (progress lines for long jobs) | `.claude/rules/jobprogress.md` |
| `cmdline/` (argparse CLI framework) | `.claude/rules/cmdline.md` |

## Templates (`templates/`)

| File | Use |
|------|-----|
| `AGENTS.project.md` | Starter agent doc — copy to `<project>/AGENTS.md` |
| `project.mdc` | Cursor rule — copy to `<project>/.cursor/rules/<name>.mdc` |

## Claude Code rules (`claude-rules/`)

Rules files for topics every project shares (`git-branches.md`, the branch policy; `cyberpower-queue.md`, the queue pointer). Edit them here;
`claude-rules/README.md` says how a machine or a repo picks them up.
