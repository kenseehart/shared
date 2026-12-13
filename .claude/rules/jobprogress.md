---
paths:
  - "jobprogress/**"
---
# Job progress (from AGENTS.md)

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
