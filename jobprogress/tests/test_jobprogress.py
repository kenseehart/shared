"""Tests for jobprogress: python3 -m unittest discover -s jobprogress/tests (from the repo root)."""
from __future__ import annotations

import io
import json
import logging
import os
import subprocess
import sys
import tempfile
import threading
import unittest
from pathlib import Path

SRC = Path(__file__).resolve().parents[1] / "src"
sys.path.insert(0, str(SRC))
import jobprogress as jp  # noqa: E402

T = "2026-12-12T18:55:48-08:00"


class Clock:
    def __init__(self, t=1_800_000_000.0):
        self.t = t

    def __call__(self):
        return self.t


def lines(buf: io.StringIO):
    return [jp.parse_line(x) for x in buf.getvalue().splitlines()]


class FormatTest(unittest.TestCase):
    def test_round_trip(self):
        d = {"t": T, "phase": "train", "phase_i": 2, "phase_n": 3, "done": 90, "total": 112, "unit": "step",
             "rate": 0.74, "rate_unit": "step/min", "eta_s": 1780, "note": "fine"}
        line = jp.format_line("progress", d)
        self.assertTrue(line.startswith("@progress {"))
        self.assertEqual(jp.parse_line(line + "\n"), jp.Event("progress", d))
        c = {"t": T, "phase": "train", "done": 90, "path": "work/ft-step090.pt"}
        self.assertEqual(jp.parse_line(jp.format_line("checkpoint", c)), jp.Event("checkpoint", c))

    def test_ordinary_lines(self):
        for s in ["", "step 90/112", "  @progress {}", "@progressive rock", "x @checkpoint {}"]:
            self.assertIsNone(jp.parse_line(s), s)

    def test_malformed_marker_lines_raise(self):
        bad = ["@progress", "@progress {", "@progress []", '@progress {"t":"%s","done":1,"total":2}' % T,
               '@progress {"t":"2026-12-12T18:55:48","done":1,"total":2,"unit":"x"}',
               '@progress {"t":"%s","done":-1,"total":2,"unit":"x"}' % T,
               '@progress {"t":"%s","done":1,"total":0,"unit":"x"}' % T,
               '@progress {"t":"%s","done":true,"total":2,"unit":"x"}' % T,
               '@progress {"t":"%s","done":1,"total":2,"unit":"x","phase_i":1}' % T,
               '@progress {"t":"%s","done":1,"total":2,"unit":"x","phase_i":3,"phase_n":2}' % T,
               '@progress {"t":"%s","done":1,"total":2,"unit":"x","rate":1}' % T,
               '@progress {"t":"%s","done":1,"total":2,"unit":"x","typo":1}' % T,
               '@checkpoint {"t":"%s"}' % T]
        for s in bad:
            with self.assertRaises(jp.ProgressFormatError, msg=s):
                jp.parse_line(s)

    def test_format_validates(self):
        with self.assertRaises(jp.ProgressFormatError):
            jp.format_line("progress", {"t": T, "done": 1})
        with self.assertRaises(jp.ProgressFormatError):
            jp.format_line("progress", {"t": T, "done": 1, "total": 2, "unit": "x", "note": "a\nb"})


class WriterTest(unittest.TestCase):
    def make(self, **kw):
        self.clock = Clock()
        self.buf = io.StringIO()
        kw.setdefault("progress_file", None)
        return jp.Progress(stream=self.buf, clock=self.clock, **kw)

    def test_first_line_and_rate_limit(self):
        p = self.make(total=1000, unit="position")
        self.assertEqual(len(lines(self.buf)), 1)           # the start is printed at once
        self.clock.t += 1
        self.assertFalse(p.update(5))                         # < 1% and < 30 s: quiet
        self.assertTrue(p.update(10))                         # 1% of total
        self.clock.t += 5
        self.assertFalse(p.update(12))
        self.clock.t += 30
        self.assertTrue(p.update(12))                         # 30 s: a heartbeat with the same done
        self.assertTrue(p.update(1000))                       # reaching total always prints
        evs = lines(self.buf)
        self.assertEqual([e.data["done"] for e in evs], [0, 10, 12, 1000])

    def test_at_most_about_100_lines_per_phase(self):
        p = self.make(total=10_000, unit="step")
        for i in range(1, 10_001):
            p.update(i)
        self.assertLessEqual(len(lines(self.buf)), 102)

    def test_rate_and_eta(self):
        p = self.make(total=112, unit="step", phase="train", phase_i=2, phase_n=3)
        self.clock.t += 600                                    # 10 steps in 10 minutes
        p.update(10, force=True)
        d = lines(self.buf)[-1].data
        self.assertEqual((d["phase"], d["phase_i"], d["phase_n"]), ("train", 2, 3))
        self.assertEqual((d["rate"], d["rate_unit"]), (1.0, "step/min"))
        self.assertEqual(d["eta_s"], 102 * 60)
        self.assertNotIn("rate", lines(self.buf)[0].data)     # nothing done yet: no rate is made up

    def test_rate_units(self):
        p = self.make(total=1e6, unit="node")
        self.clock.t += 10
        p.update(5000, force=True)
        self.assertEqual(lines(self.buf)[-1].data["rate_unit"], "node/s")
        q = self.make(total=10, unit="child")
        self.clock.t += 7200
        q.update(1, force=True)
        self.assertEqual(lines(self.buf)[-1].data["rate_unit"], "child/h")

    def test_backward_raises(self):
        p = self.make(total=10, unit="x")
        p.update(5)
        with self.assertRaises(ValueError):
            p.update(4)

    def test_phase_resets_and_prints(self):
        p = self.make(total=50, unit="child", phase="label", phase_i=1, phase_n=2)
        p.update(50)
        p.phase("train", 2, 2, total=112, unit="step")
        d = lines(self.buf)[-1].data
        self.assertEqual((d["phase"], d["done"], d["total"], d["unit"]), ("train", 0, 112, "step"))
        p.update(3)   # done from the new phase: no backward error

    def test_resume_counts_rate_from_resume_point(self):
        p = self.make(total=112, unit="step", done=90)
        self.clock.t += 60
        p.update(91, force=True)
        self.assertEqual(lines(self.buf)[-1].data["rate"], 1.0)

    def test_total_may_change(self):
        p = self.make(total=10, unit="x")
        p.update(5, total=20, force=True)
        self.assertEqual(lines(self.buf)[-1].data["total"], 20)

    def test_checkpoint(self):
        p = self.make(total=112, unit="step", phase="train")
        p.update(90)
        p.checkpoint("work/ft-step090.pt", note="every 10 steps")
        ev = lines(self.buf)[-1]
        self.assertEqual(ev.kind, "checkpoint")
        self.assertEqual((ev.data["path"], ev.data["done"], ev.data["phase"]), ("work/ft-step090.pt", 90, "train"))


class FileTest(unittest.TestCase):
    def test_progress_file_atomic_and_merged(self):
        with tempfile.TemporaryDirectory() as d:
            f = Path(d) / "sub" / "progress.json"
            buf = io.StringIO()
            p = jp.Progress(total=10, unit="x", stream=buf, progress_file=f, clock=Clock())
            p.update(10)
            p.checkpoint("w/state")
            got = jp.latest(f)
            self.assertEqual(got["progress"]["done"], 10)
            self.assertEqual(got["checkpoint"]["path"], "w/state")
            self.assertEqual(sorted(os.listdir(f.parent)), ["progress.json"])   # no temp files left

    def test_env_var(self):
        with tempfile.TemporaryDirectory() as d:
            f = Path(d) / "p.json"
            old = os.environ.get(jp.ENV_FILE)
            os.environ[jp.ENV_FILE] = str(f)
            try:
                jp.Progress(total=3, unit="x", stream=io.StringIO())
            finally:
                os.environ.pop(jp.ENV_FILE) if old is None else os.environ.__setitem__(jp.ENV_FILE, old)
            self.assertEqual(jp.latest(f)["progress"]["total"], 3)

    def test_reader_never_sees_half_a_file(self):
        with tempfile.TemporaryDirectory() as d:
            f = Path(d) / "p.json"
            stop = threading.Event()
            bad = []

            def write():
                i = 0
                while not stop.is_set():
                    i += 1
                    jp.update_file(f, jp.Event("progress", {"t": T, "done": i, "total": 1e9, "unit": "x",
                                                            "note": "y" * 150}))

            w = threading.Thread(target=write)
            w.start()
            try:
                for _ in range(2000):
                    try:
                        jp.latest(f)
                    except jp.ProgressFormatError as e:
                        bad.append(e)
            finally:
                stop.set()
                w.join()
            self.assertEqual(bad, [])

    def test_latest_missing_and_malformed(self):
        with tempfile.TemporaryDirectory() as d:
            self.assertIsNone(jp.latest(Path(d) / "none.json"))
            g = Path(d) / "bad.json"
            g.write_text('{"progress": null}')
            with self.assertRaises(jp.ProgressFormatError):
                jp.latest(g)


class FollowerTest(unittest.TestCase):
    def test_follow_growing_log(self):
        with tempfile.TemporaryDirectory() as d:
            log = Path(d) / "log.txt"
            fol = jp.LogFollower(log)
            self.assertEqual(fol.poll(), [])                  # not there yet
            ok = jp.format_line("progress", {"t": T, "done": 1, "total": 4, "unit": "x"})
            with open(log, "w") as fh:
                fh.write("hello\n" + ok[:20])                 # half a line: not read yet
                fh.flush()
                self.assertEqual(fol.poll(), [])
                fh.write(ok[20:] + "\n@progress {broken\n")
                fh.flush()
                evs = fol.poll()
                self.assertEqual([e.data["done"] for e in evs], [1])
                self.assertEqual(len(fol.errors), 1)
                self.assertEqual(fol.errors[0][0], 3)          # line number of the broken line
                cp = jp.format_line("checkpoint", {"t": T, "path": "w/s"})
                fh.write(cp)                                  # no newline: only a final poll reads it
                fh.flush()
                self.assertEqual(fol.poll(), [])
                self.assertEqual(fol.poll(final=True)[0].kind, "checkpoint")
            self.assertEqual(fol.last_progress["done"], 1)
            self.assertEqual(fol.last_checkpoint["path"], "w/s")
            self.assertEqual(fol.events, 2)

    def test_shrinking_log_raises(self):
        with tempfile.TemporaryDirectory() as d:
            log = Path(d) / "log.txt"
            log.write_text("a\nb\n")
            fol = jp.LogFollower(log)
            fol.poll()
            log.write_text("a\n")
            with self.assertRaises(RuntimeError):
                fol.poll()

    def test_scan(self):
        with tempfile.TemporaryDirectory() as d:
            log = Path(d) / "log.txt"
            buf = io.StringIO()
            p = jp.Progress(total=10, unit="x", stream=buf, progress_file=None, clock=Clock())
            p.update(10)
            log.write_text("start\n" + buf.getvalue() + "end")
            r = jp.scan(log)
            self.assertEqual(r.last_progress["done"], 10)
            self.assertEqual(r.errors, [])


class LoggingTest(unittest.TestCase):
    def test_setup_logging(self):
        buf = io.StringIO()
        log = jp.setup_logging("job", stream=buf)
        log.info("step 1")
        log.warning("slow")
        a, b = buf.getvalue().splitlines()
        stamp, msg = a.split(" ", 1)
        self.assertEqual(msg, "step 1")
        self.assertIsNotNone(__import__("datetime").datetime.fromisoformat(stamp).tzinfo)
        self.assertTrue(b.split(" ", 1)[1].startswith("WARNING: slow"))
        logging.basicConfig(force=True, handlers=[logging.NullHandler()])


class CliTest(unittest.TestCase):
    def run_cli(self, *args, env=None):
        e = {**os.environ, "PYTHONPATH": str(SRC), **(env or {})}
        return subprocess.run([sys.executable, "-m", "jobprogress", *args], capture_output=True, text=True, env=e)

    def test_emit_checkpoint_show(self):
        with tempfile.TemporaryDirectory() as d:
            pf = Path(d) / "p.json"
            r = self.run_cli("emit", "--done", "3", "--total", "8", "--unit", "file", "--phase", "copy",
                             "--phase-i", "1", "--phase-n", "2", env={jp.ENV_FILE: str(pf)})
            self.assertEqual(r.returncode, 0, r.stderr)
            ev = jp.parse_line(r.stdout)
            self.assertEqual((ev.data["done"], ev.data["total"], ev.data["phase_i"]), (3, 8, 1))
            r2 = self.run_cli("checkpoint", "--path", "w/s", "--done", "3", env={jp.ENV_FILE: str(pf)})
            self.assertEqual(r2.returncode, 0, r2.stderr)
            got = jp.latest(pf)
            self.assertEqual((got["progress"]["done"], got["checkpoint"]["path"]), (3, "w/s"))
            log = Path(d) / "log.txt"
            log.write_text("x\n" + r.stdout + "@progress nope\n")
            s = self.run_cli("show", str(log))
            self.assertEqual(s.returncode, 1)                 # the malformed line is reported, not skipped
            out = json.loads(s.stdout)
            self.assertEqual(out["progress"]["done"], 3)
            self.assertEqual(len(out["errors"]), 1)

    def test_bad_emit_fails(self):
        r = self.run_cli("emit", "--done", "3", "--total", "0", "--unit", "file")
        self.assertEqual(r.returncode, 2)
        self.assertIn("total", r.stderr)


if __name__ == "__main__":
    unittest.main()


class StopTests(unittest.TestCase):
    def test_stop_file(self):
        import tempfile
        with tempfile.TemporaryDirectory() as d:
            f = os.path.join(d, "stop")
            env = {jp.ENV_STOP: f}
            self.assertFalse(jp.stop_requested(env))
            self.assertFalse(jp.stop_requested({}))
            jp.exit_if_stopped(environ=env)            # no file: returns
            open(f, "w").close()
            self.assertTrue(jp.stop_requested(env))
            out = io.StringIO()
            p = jp.Progress(10, "steps", stream=out, progress_file=None)
            p.update(4)
            with self.assertRaises(SystemExit) as cm:
                jp.exit_if_stopped(p, environ=env)
            self.assertEqual(cm.exception.code, jp.EXIT_STOPPED)
            last = jp.parse_line(out.getvalue().strip().splitlines()[-1])
            self.assertEqual((last.data["done"], last.data["note"][:6]), (4, "paused"))
