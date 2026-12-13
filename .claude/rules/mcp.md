---
paths:
  - "mcp/**"
---
# MCP (from AGENTS.md)

## MCP (`mcp/`)

| Path | Role |
|------|------|
| `starter_server.py` | FastMCP boilerplate for **project-specific** tool servers |
| `src/ken_mcp/` | Shared `PersonalAuthProvider` for Claude.ai OAuth MCP connectors |
| `github/` | Shared **GitHub MCP** install for all projects (issues, PRs, repos) |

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
