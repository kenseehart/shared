"""Machine-readable progress lines for long jobs.

A long job logs as usual and adds one progress line now and then:

    @progress {"t":"2026-12-12T18:55:48-08:00","phase":"train","phase_i":2,"phase_n":3,"done":90,"total":112,"unit":"step"}
    @checkpoint {"t":"2026-12-12T18:56:02-08:00","phase":"train","done":90,"path":"work/ft-step090.pt"}

The marker, one space, one JSON object, on a line of its own in the job's normal output (stdout or stderr).
Every other line is ordinary log text. This package holds the format, so the writer (a job) and the reader
(the cyberpower queue's runner and panel) can never drift apart. Standard library only.

Writer (a Python job):

    from jobprogress import Progress, setup_logging
    log = setup_logging()
    p = Progress(total=112, unit="step", phase="train", phase_i=2, phase_n=3)
    for step in range(112):
        ...
        p.update(step + 1)              # prints a line at most every 30 s, or each 1% of total
    p.checkpoint("work/ft-step112.pt")

Shell jobs: ``python -m jobprogress emit --done 3 --total 8 --unit file``.

Pause: the cyberpower queue asks running jobs to stop by creating the file named in ``$JOB_STOP_FILE``. A job
checks between steps (``stop_requested()``), saves its work, and exits with ``EXIT_STOPPED`` (75); the queue
then runs it again as the same job, so it must resume from what it saved. ``exit_if_stopped(progress)`` does
the check, prints a last progress line saying so, and exits. Shell: ``[ -e "${JOB_STOP_FILE:-/nonexistent}" ]
&& exit 75`` between steps.

Reader: ``parse_line(line)``, ``LogFollower(path).poll()`` (follows a growing log), ``scan(path)`` (a whole
log), ``latest(path)`` (the JOB_PROGRESS_FILE a writer keeps up to date).

No fallbacks: a line that starts with a marker but is not a valid event raises ProgressFormatError (the
follower collects these in .errors so a runner can show them), and ``done`` going backward within a phase
raises ValueError in the writer.
"""
from __future__ import annotations

import datetime as dt
import json
import logging
import math
import os
import re
import sys
import time
from dataclasses import dataclass, field
from pathlib import Path
from typing import Callable, TextIO

__all__ = ["MARKS", "ENV_FILE", "ProgressFormatError", "Event", "now_iso", "validate", "format_line",
           "parse_line", "write_atomic", "latest", "update_file", "LogFollower", "scan", "Progress",
           "setup_logging", "ENV_STOP", "EXIT_STOPPED", "stop_requested", "exit_if_stopped"]
__version__ = "0.2.0"

MARKS = {"progress": "@progress", "checkpoint": "@checkpoint"}
ENV_FILE = "JOB_PROGRESS_FILE"
ENV_STOP = "JOB_STOP_FILE"   # the queue creates this file to ask a running job to save and stop
EXIT_STOPPED = 75            # the exit code that tells the queue "stopped as asked, run me again later"
_MARK_RE = re.compile(r"^@(progress|checkpoint)(?=\s|$)")
_FIELDS = {
    "progress": ({"t", "done", "total", "unit"},
                 {"phase", "phase_i", "phase_n", "rate", "rate_unit", "eta_s", "note"}),
    "checkpoint": ({"t", "path"}, {"phase", "done", "note"}),
}
NOTE_MAX = 200


class ProgressFormatError(ValueError):
    """A line or file that claims to be progress but does not follow the format."""


@dataclass(frozen=True)
class Event:
    kind: str           # "progress" or "checkpoint"
    data: dict


def now_iso(clock: Callable[[], float] = time.time) -> str:
    """Local time with its UTC offset, to the second (2026-12-12T18:55:48-08:00)."""
    return dt.datetime.fromtimestamp(clock()).astimezone().isoformat(timespec="seconds")


def _num(v) -> bool:
    return isinstance(v, (int, float)) and not isinstance(v, bool) and math.isfinite(v)


def _int(v) -> bool:
    return isinstance(v, int) and not isinstance(v, bool)


def validate(kind: str, data: dict) -> dict:
    """Return data if it is a valid event of this kind; raise ProgressFormatError naming what is wrong."""
    if kind not in _FIELDS:
        raise ProgressFormatError(f"unknown event kind {kind!r} (one of {sorted(_FIELDS)})")
    if not isinstance(data, dict):
        raise ProgressFormatError(f"{kind} event must be a JSON object, not {type(data).__name__}")
    required, optional = _FIELDS[kind]
    missing = required - data.keys()
    if missing:
        raise ProgressFormatError(f"{kind} event lacks {sorted(missing)}")
    unknown = data.keys() - required - optional
    if unknown:
        raise ProgressFormatError(f"{kind} event has unknown fields {sorted(unknown)}")

    t = data["t"]
    if not isinstance(t, str):
        raise ProgressFormatError("t must be a string")
    try:
        when = dt.datetime.fromisoformat(t)
    except ValueError as e:
        raise ProgressFormatError(f"t {t!r} is not an ISO time: {e}") from None
    if when.tzinfo is None:
        raise ProgressFormatError(f"t {t!r} has no UTC offset")

    if "done" in data and not (_num(data["done"]) and data["done"] >= 0):
        raise ProgressFormatError(f"done must be a number >= 0, not {data['done']!r}")
    if kind == "progress":
        if not (_num(data["total"]) and data["total"] > 0):
            raise ProgressFormatError(f"total must be a number > 0, not {data['total']!r}")
        if not (isinstance(data["unit"], str) and data["unit"].strip()):
            raise ProgressFormatError("unit must be a non-empty string")
        if ("phase_i" in data) != ("phase_n" in data):
            raise ProgressFormatError("phase_i and phase_n come together")
        if "phase_i" in data:
            i, n = data["phase_i"], data["phase_n"]
            if not (_int(i) and _int(n) and 1 <= i <= n):
                raise ProgressFormatError(f"phase_i/phase_n must be whole numbers, 1 <= i <= n, not {i!r}/{n!r}")
        if ("rate" in data) != ("rate_unit" in data):
            raise ProgressFormatError("rate and rate_unit come together")
        if "rate" in data:
            if not (_num(data["rate"]) and data["rate"] >= 0):
                raise ProgressFormatError(f"rate must be a number >= 0, not {data['rate']!r}")
            if not (isinstance(data["rate_unit"], str) and data["rate_unit"].strip()):
                raise ProgressFormatError("rate_unit must be a non-empty string")
        if "eta_s" in data and not (_num(data["eta_s"]) and data["eta_s"] >= 0):
            raise ProgressFormatError(f"eta_s must be a number >= 0, not {data['eta_s']!r}")
    else:
        if not (isinstance(data["path"], str) and data["path"].strip()):
            raise ProgressFormatError("path must be a non-empty string")
    if "phase" in data and not (isinstance(data["phase"], str) and data["phase"].strip()):
        raise ProgressFormatError("phase must be a non-empty string")
    if "note" in data:
        note = data["note"]
        if not isinstance(note, str) or "\n" in note or "\r" in note or len(note) > NOTE_MAX:
            raise ProgressFormatError(f"note must be one line of at most {NOTE_MAX} characters")
    return data


def format_line(kind: str, data: dict) -> str:
    """The line for an event, without a newline. Validates first."""
    validate(kind, data)
    return f"{MARKS[kind]} {json.dumps(data, separators=(',', ':'), ensure_ascii=False)}"


def parse_line(line: str) -> Event | None:
    """The event on a log line, or None for an ordinary line. A line that starts with a marker but is not
    a valid event raises ProgressFormatError."""
    line = line.rstrip("\r\n")
    m = _MARK_RE.match(line)
    if not m:
        return None
    kind = m.group(1)
    body = line[m.end():].strip()
    if not body:
        raise ProgressFormatError(f"{MARKS[kind]} line has no JSON object")
    try:
        data = json.loads(body)
    except json.JSONDecodeError as e:
        raise ProgressFormatError(f"{MARKS[kind]} line is not JSON: {e}") from None
    return Event(kind, validate(kind, data))


def write_atomic(path: str | os.PathLike, obj) -> None:
    """Write obj as JSON to path so a reader never sees a half-written file."""
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.parent / f".{path.name}.{os.getpid()}.tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        fh.write(json.dumps(obj, indent=1, ensure_ascii=False) + "\n")
        fh.flush()
        os.fsync(fh.fileno())
    os.replace(tmp, path)


def latest(path: str | os.PathLike) -> dict | None:
    """The progress file a writer keeps ({"updated", "progress", "checkpoint"}), or None if it does not
    exist yet. A malformed file raises ProgressFormatError."""
    path = Path(path)
    if not path.exists():
        return None
    try:
        obj = json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as e:
        raise ProgressFormatError(f"{path} is not JSON: {e}") from None
    if not isinstance(obj, dict) or set(obj) != {"updated", "progress", "checkpoint"}:
        raise ProgressFormatError(f"{path} must hold exactly updated, progress and checkpoint")
    for kind in ("progress", "checkpoint"):
        if obj[kind] is not None:
            validate(kind, obj[kind])
    return obj


def update_file(path: str | os.PathLike, event: Event) -> None:
    """Record event as the latest of its kind in the progress file at path, keeping the other kind."""
    cur = latest(path) or {"updated": None, "progress": None, "checkpoint": None}
    cur[event.kind] = event.data
    cur["updated"] = event.data["t"]
    write_atomic(path, cur)


@dataclass
class LogFollower:
    """Follow a growing log file: each poll() returns the events in the lines added since the last poll.
    Malformed marker lines go to .errors as (line number, text, reason) and are not returned."""
    path: Path
    offset: int = 0
    lineno: int = 0
    last_progress: dict | None = None
    last_checkpoint: dict | None = None
    events: int = 0
    errors: list = field(default_factory=list)
    _partial: bytes = b""

    def __post_init__(self):
        self.path = Path(self.path)

    def poll(self, final: bool = False) -> list[Event]:
        """New events since the last poll. With final, a last line without a newline counts too (the
        writer is gone)."""
        if not self.path.exists():
            if self.offset:
                raise RuntimeError(f"{self.path} disappeared after {self.offset} bytes were read")
            return []
        size = self.path.stat().st_size
        if size < self.offset:
            raise RuntimeError(f"{self.path} shrank from {self.offset} to {size} bytes: a log must only grow")
        with open(self.path, "rb") as fh:
            fh.seek(self.offset)
            chunk = fh.read(size - self.offset)
        self.offset += len(chunk)
        data = self._partial + chunk
        lines = data.split(b"\n")
        self._partial = lines.pop()
        if final and self._partial:
            lines.append(self._partial)
            self._partial = b""
        out = []
        for raw in lines:
            self.lineno += 1
            text = raw.decode("utf-8", errors="replace")
            try:
                ev = parse_line(text)
            except ProgressFormatError as e:
                self.errors.append((self.lineno, text[:300], str(e)))
                continue
            if ev is None:
                continue
            self.events += 1
            if ev.kind == "progress":
                self.last_progress = ev.data
            else:
                self.last_checkpoint = ev.data
            out.append(ev)
        return out


def scan(path: str | os.PathLike) -> LogFollower:
    """Read a whole log once; the follower it returns holds the last progress, last checkpoint and errors."""
    f = LogFollower(Path(path))
    f.poll(final=True)
    return f


def _sig3(x: float) -> float:
    return float(f"{x:.3g}")


class Progress:
    """Report a job's progress as @progress lines on stdout (and in JOB_PROGRESS_FILE when it is set).

    update(done) prints a line when 30 s have passed since the last one, when done has moved by 1% of total
    since then, or when done reaches total; calling it with the same done is how a job says it is still
    alive. A resumed job passes done= (its rate then counts from the resume point). phase() starts a new stage and checkpoint() records what a restart could resume from; both print
    at once. Rate and ETA are worked out from the start of the current phase.
    """

    _ENV = object()

    def __init__(self, total: float, unit: str, *, phase: str | None = None, phase_i: int | None = None,
                 phase_n: int | None = None, done: float = 0, stream: TextIO | None = None,
                 progress_file=_ENV,
                 min_interval_s: float = 30.0, min_step_frac: float = 0.01,
                 clock: Callable[[], float] = time.time):
        self._stream = stream
        pf = os.environ.get(ENV_FILE) if progress_file is Progress._ENV else progress_file
        self._file = Path(pf) if pf else None
        self.min_interval_s = min_interval_s
        self.min_step_frac = min_step_frac
        self._clock = clock
        self._checkpoint: dict | None = None
        self._start_phase(phase, phase_i, phase_n, total, unit, done=done)
        self._emit_progress()

    # -- state
    def _start_phase(self, name, i, n, total, unit, done):
        self.phase_name, self.phase_i, self.phase_n = name, i, n
        self.total, self.unit = total, unit
        self.done = done
        self._phase_t0, self._phase_done0 = self._clock(), done
        self._last_t: float | None = None
        self._last_done: float | None = None

    @property
    def stream(self) -> TextIO:
        return self._stream if self._stream is not None else sys.stdout

    def phase(self, name: str, i: int | None = None, n: int | None = None, *, total: float,
              unit: str | None = None, done: float = 0) -> None:
        """Start the next stage of the job (e.g. "train", 2, 3) with its own total and unit; prints at once."""
        self._start_phase(name, i, n, total, unit or self.unit, done)
        self._emit_progress()

    def update(self, done: float, *, total: float | None = None, note: str | None = None,
               force: bool = False) -> bool:
        """Record done (never less than before within a phase). Returns whether a line was printed."""
        if done < self.done:
            raise ValueError(f"done went backward in phase {self.phase_name!r}: {self.done} -> {done}")
        self.done = done
        if total is not None:
            self.total = total
        now = self._clock()
        due = (force or self._last_t is None or now - self._last_t >= self.min_interval_s
               or (self.done - self._last_done) >= self.min_step_frac * self.total
               or (self.done >= self.total and self._last_done < self.total))
        if due:
            self._emit_progress(note)
        return due

    def advance(self, n: float = 1, **kw) -> bool:
        return self.update(self.done + n, **kw)

    def checkpoint(self, path: str | os.PathLike, *, note: str | None = None) -> None:
        """Record that a restart could resume from path (written atomically by the job first)."""
        data = {"t": now_iso(self._clock), "path": str(path), "done": self.done}
        if self.phase_name:
            data["phase"] = self.phase_name
        if note:
            data["note"] = note
        self._write(Event("checkpoint", data))

    def finish(self, note: str | None = None) -> None:
        """Print the current state now (the last line of a phase or the job)."""
        self._emit_progress(note)

    # -- output
    def event(self, note: str | None = None) -> dict:
        now = self._clock()
        data = {"t": now_iso(self._clock)}
        if self.phase_name:
            data["phase"] = self.phase_name
        if self.phase_i is not None:
            data.update(phase_i=self.phase_i, phase_n=self.phase_n)
        data.update(done=self.done, total=self.total, unit=self.unit)
        elapsed, moved = now - self._phase_t0, self.done - self._phase_done0
        if elapsed > 0 and moved > 0:
            per_s = moved / elapsed
            for scale, suffix in ((1, "s"), (60, "min"), (3600, "h")):
                if per_s * scale >= 1 or suffix == "h":
                    data.update(rate=_sig3(per_s * scale), rate_unit=f"{self.unit}/{suffix}")
                    break
            data["eta_s"] = round(max(0.0, self.total - self.done) / per_s)
        if note:
            data["note"] = note
        return data

    def _emit_progress(self, note: str | None = None) -> None:
        self._write(Event("progress", self.event(note)))
        self._last_t, self._last_done = self._clock(), self.done

    def _write(self, ev: Event) -> None:
        line = format_line(ev.kind, ev.data)
        s = self.stream
        s.write(line + "\n")
        s.flush()
        if self._file is not None:
            update_file(self._file, ev)


class _Formatter(logging.Formatter):
    def formatTime(self, record, datefmt=None):  # noqa: N802 - logging's name
        return dt.datetime.fromtimestamp(record.created).astimezone().isoformat(timespec="seconds")

    def format(self, record):
        msg = super().format(record)
        if record.levelno >= logging.WARNING:
            head, _, rest = msg.partition(" ")
            return f"{head} {record.levelname}: {rest}"
        return msg


def setup_logging(name: str | None = None, *, level: int = logging.INFO,
                  stream: TextIO | None = None) -> logging.Logger:
    """The same log lines for every job: '<local ISO time with offset> <message>' (WARNING and above say
    so), on stdout, flushed per line. Replaces any handlers already on the root logger."""
    handler = logging.StreamHandler(stream if stream is not None else sys.stdout)
    handler.setFormatter(_Formatter("%(asctime)s %(message)s"))
    logging.basicConfig(level=level, handlers=[handler], force=True)
    return logging.getLogger(name)


def stop_requested(environ=None) -> bool:
    """True when the queue has asked this job to stop (the file named by $JOB_STOP_FILE exists). Outside the
    queue (no $JOB_STOP_FILE) it is always False."""
    path = (os.environ if environ is None else environ).get(ENV_STOP)
    return bool(path) and os.path.exists(path)


def exit_if_stopped(progress: "Progress | None" = None, note: str = "paused: work saved, stopping to resume later",
                    environ=None) -> None:
    """Call between steps, after saving work: if a stop was asked for, print a last progress line with the note
    (when given a Progress) and exit with EXIT_STOPPED."""
    if stop_requested(environ):
        if progress is not None:
            progress.finish(note=note)
        raise SystemExit(EXIT_STOPPED)
