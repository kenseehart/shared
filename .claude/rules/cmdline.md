---
paths:
  - "cmdline/**"
  - "commandline.py"
---
# CLI framework (from AGENTS.md)

## CLI (`cmdline/`)

Decorator-driven argparse framework. Declare commands with `@cmd` on functions; `optarg()` for flags.

```python
from cmdline import cmd, create_parser, optarg, run_cli, cmds
```

Install in a project via editable path: `cmdline = { path = "../shared/cmdline", editable = true }`.

See workspace rule **`cli-development`** (`.cursor/rules/cli-development.mdc`).

`commandline.py` at repo root is a deprecated shim — import `cmdline` directly.
