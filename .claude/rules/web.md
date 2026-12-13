---
paths:
  - "web/**"
  - "templates/**"
---
# Web components, agi.green verdict, deploy (from AGENTS.md)

## Chat widget (`web/chat/`)

Claude-inspired chat UI extracted and modernized from the legacy agi.green Vue frontend.

| File | Role |
|------|------|
| `agi-chat.css` | Warm light theme, user/assistant bubbles, sticky input |
| `agi-chat.js` | `AgiChat` class — append messages, typing indicator, markdown via marked.js CDN |
| `demo.html` | Standalone preview with mock responses |

**Integrate** by linking CSS/JS from your site's static dir, or copy the two files into a project. Wire `onSend` to your backend (FastAPI, aiohttp, MCP bridge, etc.).

Do **not** pull in Vue, RabbitMQ, or Docker from agi.green for new sites.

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
