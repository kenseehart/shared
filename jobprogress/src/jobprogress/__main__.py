"""Command line for shell jobs and for reading:

    python -m jobprogress emit --done 3 --total 8 --unit file [--phase copy --phase-i 1 --phase-n 2] [--note ...]
    python -m jobprogress checkpoint --path work/state.json [--phase copy] [--done 3] [--note ...]
    python -m jobprogress show <log file or progress file>

emit and checkpoint print the line on stdout and, when JOB_PROGRESS_FILE is set, record it there too.
show prints the latest progress and checkpoint; it exits 1 if the log holds malformed progress lines.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
from pathlib import Path

from . import ENV_FILE, Event, ProgressFormatError, format_line, latest, now_iso, scan, update_file


def _emit(kind: str, data: dict) -> int:
    print(format_line(kind, data), flush=True)
    pf = os.environ.get(ENV_FILE)
    if pf:
        update_file(pf, Event(kind, data))
    return 0


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(prog="python -m jobprogress", description=__doc__.split("\n")[0])
    sub = ap.add_subparsers(dest="cmd", required=True)
    e = sub.add_parser("emit", help="print a @progress line")
    e.add_argument("--done", type=float, required=True)
    e.add_argument("--total", type=float, required=True)
    e.add_argument("--unit", required=True)
    e.add_argument("--phase")
    e.add_argument("--phase-i", type=int)
    e.add_argument("--phase-n", type=int)
    e.add_argument("--note")
    c = sub.add_parser("checkpoint", help="print a @checkpoint line")
    c.add_argument("--path", required=True)
    c.add_argument("--phase")
    c.add_argument("--done", type=float)
    c.add_argument("--note")
    s = sub.add_parser("show", help="the latest progress in a log or progress file")
    s.add_argument("file")
    a = ap.parse_args(argv)

    def num(x: float):
        return int(x) if x is not None and float(x).is_integer() else x

    try:
        if a.cmd == "emit":
            d = {"t": now_iso()}
            if a.phase:
                d["phase"] = a.phase
            if a.phase_i is not None or a.phase_n is not None:
                d.update(phase_i=a.phase_i, phase_n=a.phase_n)
            d.update(done=num(a.done), total=num(a.total), unit=a.unit)
            if a.note:
                d["note"] = a.note
            return _emit("progress", d)
        if a.cmd == "checkpoint":
            d = {"t": now_iso(), "path": a.path}
            if a.phase:
                d["phase"] = a.phase
            if a.done is not None:
                d["done"] = num(a.done)
            if a.note:
                d["note"] = a.note
            return _emit("checkpoint", d)
        f = Path(a.file)
        if not f.exists():
            print(f"{f} does not exist", file=sys.stderr)
            return 2
        if f.suffix == ".json":
            print(json.dumps(latest(f), indent=1))
            return 0
        r = scan(f)
        print(json.dumps({"progress": r.last_progress, "checkpoint": r.last_checkpoint, "events": r.events,
                          "errors": [{"line": n, "text": t, "reason": why} for n, t, why in r.errors]}, indent=1))
        return 1 if r.errors else 0
    except ProgressFormatError as err:
        print(f"jobprogress: {err}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())
