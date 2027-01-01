#!/usr/bin/env python3
"""site_deploy.py - deploy one of Ken's web sites to A2 by rsync over SSH, to stage or live.

The one deploy for every site (Ken, 2026-12-13: "I want a unified policy"; then "let's go with the
tags", "add stage subdomains"). The composite action next to this file (action.yml) runs it; each
site repo calls that action at a pinned commit of kenseehart/shared. Policy:
claude-rules/deploy-policy.md.

    site_deploy.py plan       # what this run does (event, ref, MODE, TAG); checks out the commit
    site_deploy.py MANIFEST --target=stage|live [--preview] [--release] [--allow-mass-delete]

--release tags the checked-out commit deploy-YYYYMMDD-HHMM (UTC), pushes the tag, then deploys it
live. A run started by a workflow's own token starts no other workflow, so the tag and its deploy
are one run.

Two targets, each with its own rrsync-confined key (kenseehart/host sites.yaml, per site and tier):

  stage  every push to main. The key's root is ~/stage/<domain>; the docroot of stage.<domain> is
         its public/ folder, so a PHP site's data next to its docroot (siteauth's .siteauth/, the
         church site's hinarios-data/) is stage's own copy. Pages get noindex (robots.txt and an
         X-Robots-Tag header). Success sets the commit status site-deploy/stage.
  live   a deploy-* tag: one pushed by hand, made by the Release run, or an older one to roll back.
         The key's root is the docroot ~/<domain>. Only a commit of main whose stage deploy passed,
         or, where the workflow says content-releases: 'true', what the site's own agent published
         (web/siteagent, its Publish button): see content_release().

MANIFEST is the site's host.yaml. Keys read here:

    domain: example.com
    proxied: true           # behind Cloudflare's proxy: purge the live cache after a change
    static:
      local: site           # relative to the manifest's directory
      remote: .             # relative to the key's root: "." is the docroot, "y" is docroot/y
      verify: [index.html]  # optional; files read back from the origin after the sync
      ssh_host, ssh_user    # optional; else the SSH_HOST / SSH_USER environment
      excludes: [...]
      extra_folders:        # optional; more folders synced the same way (local, remote, verify)
        - {local: ..., remote: ...}

Every step fails the run at the first thing that is wrong (no fallbacks):
  1. the ref must match the target (above), the key must be rrsync-confined (a key that can run a
     shell command is refused: with it "." would be the account's home), each folder must hold
     files and no Git LFS pointer;
  2. a dry run first: more than a quarter of the server's files deleted is refused unless
     --allow-mass-delete;
  3. rsync -rlpcz --delete-after --delay-updates: compared by content, so an unchanged file is left
     exactly as it is; changed files land together at the end and deletions come last. Never
     -a/-t: a fresh checkout gives every file a new mtime, and -t rewrites every file's mtime;
  4. what the host writes into a docroot (.well-known/, error_log, .user.ini, php.ini, .ftpquota,
     cgi-bin/) is never touched;
  5. the verify files are read back from the origin server (the name resolved to the SSH host, so
     Cloudflare is not in the way) and must be byte-identical to what was uploaded;
  6. live and proxied: Cloudflare's cache is purged when anything changed, and a failed purge
     fails the run.

--preview is a dry run: it lists every upload and deletion and changes nothing.

Environment: SSH_KEY_FILE (required), SSH_HOST, SSH_USER, GITHUB_REF, GITHUB_SHA,
GITHUB_REPOSITORY, GITHUB_TOKEN (commit statuses), CONTENT_RELEASES ('true' or not), CLOUDFLARE_API_TOKEN and CLOUDFLARE_ZONE_ID
(proxied sites, live), ROLLBACK_TAG, GITHUB_STEP_SUMMARY, GITHUB_OUTPUT,
SITE_DEPLOY_TARGET_ROOT (tests only: sync into this local directory instead of over SSH).
"""
from __future__ import annotations

import json
import os
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from dataclasses import dataclass, field
from pathlib import Path

import yaml

# Written on the server by cPanel, AutoSSL and PHP: never deleted or replaced by a deploy.
PROTECT = ["P /.well-known/***", "P error_log", "P /.user.ini", "P /php.ini", "P /.ftpquota", "P /cgi-bin/***"]
LIVE_VERSION = "webdev/lib/built.json"     # what web/siteagent/install writes: the commit the live site was built from
LFS_MAGIC = b"version https://git-lfs.github.com/spec/v1"
ITEM = re.compile(r"^(\S{11}|\*deleting)\s+(.*)$")
STATS_FILES = re.compile(r"^Number of files: [\d,]+(?: \((.*)\))?$", re.M)
STATUS_CONTEXT = "site-deploy/stage"
MASS_DELETE_SHARE = 0.25
MASS_DELETE_MIN = 20          # a handful of deletions is never "mass", whatever the share
PURGE_URL_LIMIT = 30          # Cloudflare takes 30 URLs a call; more changes purge the zone
STAGE_PUBLIC = "public"
NOINDEX_HTACCESS = (
    "# Added by the stage deploy (kenseehart/shared web/site-deploy): stage is never indexed.\n"
    "<IfModule mod_headers.c>\n"
    '  Header always set X-Robots-Tag "noindex, nofollow"\n'
    "</IfModule>\n"
)
NOINDEX_ROBOTS = "# stage: not for search engines (kenseehart/shared web/site-deploy)\nUser-agent: *\nDisallow: /\n"


class DeployError(Exception):
    pass


@dataclass
class Folder:
    local: Path
    remote: str        # relative to the docroot: "." or "y"
    verify: list[str]


@dataclass
class Site:
    domain: str
    proxied: bool
    ssh_host: str | None
    ssh_user: str | None
    excludes: list[str]
    folders: list[Folder] = field(default_factory=list)


def clean_remote(remote: str) -> str:
    if not isinstance(remote, str) or not remote.strip():     # never read as ".", the whole docroot
        raise DeployError(f"remote {remote!r} is empty: write '.' for the docroot itself, or the folder in it")
    r = remote.strip().strip("/")
    if r.startswith("~") or str(remote).strip().startswith("/"):
        raise DeployError(f"remote {remote!r}: give it relative to the docroot ('.' or a folder); the key is "
                          "rrsync-confined to the docroot (kenseehart/host sites.yaml)")
    parts = r.split("/")      # "./y", "y//z" and the like would pass for another folder than they are
    if r != "." and {"", ".", ".."} & set(parts) or not re.fullmatch(r"[A-Za-z0-9._/-]+", r):
        raise DeployError(f"remote {remote!r} is not a plain folder inside the docroot")
    return r


def load_site(manifest: Path) -> Site:
    raw = yaml.safe_load(manifest.read_text()) or {}
    for key in ("domain", "static"):
        if key not in raw:
            raise DeployError(f"{manifest}: missing {key}:")
    if "release" in raw:
        raise DeployError(f"{manifest}: release: is gone; main deploys stage and a deploy-* tag deploys live")
    proxied = raw.get("proxied", False)
    if not isinstance(proxied, bool):
        raise DeployError(f"{manifest}: proxied is {proxied!r}; it is true or false")
    static = raw["static"]
    if static.get("transport", "rsync") != "rsync":
        raise DeployError(f"{manifest}: static.transport is {static['transport']!r}; only rsync deploys")
    site = Site(domain=raw["domain"], proxied=proxied, ssh_host=static.get("ssh_host"),
                ssh_user=static.get("ssh_user"), excludes=list(static.get("excludes", [])))
    for spec in [static, *static.get("extra_folders", [])]:
        for key in ("local", "remote"):
            if key not in spec:
                raise DeployError(f"{manifest}: a folder has no {key}:")
        if not isinstance(spec["local"], str) or not spec["local"].strip():     # never read as the whole repo
            raise DeployError(f"{manifest}: local {spec['local']!r} is empty: name the folder to deploy")
        local = (manifest.parent / spec["local"]).resolve()
        verify = spec.get("verify")
        if verify is None:
            verify = ["index.html"] if (local / "index.html").is_file() else []
        site.folders.append(Folder(local=local, remote=clean_remote(spec["remote"]), verify=list(verify)))
    remotes = [f.remote for f in site.folders]
    if len(set(remotes)) != len(remotes):
        raise DeployError(f"{manifest}: two folders deploy to the same remote")
    return site


def key_path(target: str, folder: Folder) -> str:
    """Where a folder goes, relative to the target key's root."""
    if target == "live":
        return folder.remote
    return STAGE_PUBLIC if folder.remote == "." else f"{STAGE_PUBLIC}/{folder.remote}"


def host_name(site: Site, target: str) -> str:
    return site.domain if target == "live" else f"stage.{site.domain}"


def folder_url(site: Site, target: str, folder: Folder) -> str:
    base = f"https://{host_name(site, target)}/"
    return base if folder.remote == "." else f"{base}{folder.remote}/"


def run(cmd: list[str], **kw) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, check=True, **kw)


def git(*args: str) -> str:
    return run(["git", *args], capture_output=True, text=True).stdout.strip()


def on_main(sha: str) -> bool:
    run(["git", "fetch", "--quiet", "--no-tags", "origin", "+refs/heads/main:refs/remotes/origin/main"])
    return subprocess.run(["git", "merge-base", "--is-ancestor", sha, "refs/remotes/origin/main"]).returncode == 0


def github(method: str, path: str, body: dict | None = None) -> dict:
    token = os.environ.get("GITHUB_TOKEN")
    if not token:
        raise DeployError("GITHUB_TOKEN is not set: the action needs github-token (statuses: write)")
    req = urllib.request.Request(
        f"https://api.github.com{path}", method=method,
        data=json.dumps(body).encode() if body is not None else None,
        headers={"Authorization": f"Bearer {token}", "Accept": "application/vnd.github+json",
                 "X-GitHub-Api-Version": "2022-11-28"})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            return json.load(r)
    except urllib.error.HTTPError as e:
        raise DeployError(f"GitHub {method} {path}: HTTP {e.code} {e.read().decode(errors='replace')[:300]}")


def stage_passed(sha: str) -> bool:
    repo = os.environ["GITHUB_REPOSITORY"]
    statuses = github("GET", f"/repos/{repo}/commits/{sha}/statuses?per_page=100")
    for s in statuses:   # newest first
        if s.get("context") == STATUS_CONTEXT:
            return s.get("state") == "success"
    return False


def content_release(sha: str, folders: list[str]) -> str:
    """What the agent's Publish button makes: one commit on top of the version that is live, which is a commit
    of main or another such release. It changes only files of the site's folders, none of them PHP or a dotfile,
    and each is byte for byte what stage showed: the commit names the commit of main it took them from
    (Published-From), whose stage deploy passed. Returns the commit of main it all stands on."""
    while not on_main(sha):
        short = sha[:12]
        parents = git("rev-list", "--parents", "-n", "1", sha).split()[1:]
        source = re.findall(r"^Published-From: ([0-9a-f]{40})$", git("log", "-1", "--format=%B", sha), re.M)
        if len(parents) != 1 or len(source) != 1:
            raise DeployError(f"{short} is not a commit of main, nor one that the site's agent published")
        if not on_main(source[0]) or not stage_passed(source[0]):
            raise DeployError(f"{short} was published from {source[0][:12]}, which is not a commit of main with a passed stage deploy")
        paths = [p for p in git("diff-tree", "-r", "-z", "--no-renames", "--name-only", parents[0], sha).split("\0") if p]
        for path in paths:
            if not any(path.startswith(f"{f}/") for f in folders):
                raise DeployError(f"{short} changes {path}, which is not one of the site's files")
            if re.search(r"(^|/)\.|\.(php|phtml|phar)$", path, re.I):
                raise DeployError(f"{short} changes {path}: code and settings go live only by a release of main")
        # the same blob and mode there, or gone there too
        differ = subprocess.run(["git", "--literal-pathspecs", "diff", "--quiet", source[0], sha, "--", *paths]).returncode if paths else 0
        if differ:
            raise DeployError(f"{short} has files that are not as they were on stage ({source[0][:12]})")
        sha = parents[0]
    return sha


def check_ref(target: str, preview: bool, folders: list[str] = ()) -> str:
    """The commit to deploy, after refusing any ref the target does not allow."""
    ref = os.environ.get("GITHUB_REF", "")
    sha = git("rev-parse", "HEAD")
    if preview:
        return sha
    if target == "stage":
        if ref != "refs/heads/main":
            raise DeployError(f"stage deploys only main, not {ref!r}")
        return sha
    tag = os.environ.get("ROLLBACK_TAG") or (ref[len("refs/tags/"):] if ref.startswith("refs/tags/") else "")
    if not tag.startswith("deploy-"):
        raise DeployError(f"live deploys only a deploy-* tag, not {ref!r} (run Release, or push a deploy-* tag)")
    tagged = git("rev-parse", f"refs/tags/{tag}^{{commit}}")
    if tagged != sha:
        raise DeployError(f"checked out {sha[:12]}, but {tag} is {tagged[:12]}")
    base = sha
    if not on_main(sha):
        if os.environ.get("CONTENT_RELEASES") != "true":
            raise DeployError(f"{tag} ({sha[:12]}) is not a commit of main: tag a commit of main")
        base = content_release(sha, list(folders))
    if not stage_passed(base):
        raise DeployError(f"{tag} ({base[:12]}) has no passed stage deploy ({STATUS_CONTEXT}): "
                          "push it to main, check stage, then release")
    return sha


def sent_files(folder: Path, excludes: list[str]) -> list[Path]:
    """The files rsync would upload from folder, with the manifest's excludes (rsync's own matching)."""
    with tempfile.TemporaryDirectory() as empty:
        args = ["rsync", "-rn", "--out-format=%n"]
        for pattern in excludes:
            args += ["--exclude", pattern]
        proc = subprocess.run(args + [f"{folder}/", f"{empty}/"], capture_output=True, text=True)
    if proc.returncode != 0:
        raise DeployError(f"rsync could not list {folder}: {proc.stderr.strip()}")
    return [folder / n for n in proc.stdout.splitlines() if n and not n.endswith("/")]


def lfs_pointers(folder: Path, excludes: list[str] = ()) -> list[str]:
    """Uploaded files that are Git LFS pointers; an excluded file is never uploaded, so never counts."""
    bad = []
    for p in sent_files(folder, list(excludes)):
        if p.is_file() and not p.is_symlink() and p.stat().st_size < 1024:
            with p.open("rb") as f:
                if f.read(len(LFS_MAGIC)) == LFS_MAGIC:
                    bad.append(str(p.relative_to(folder)))
    return bad


def stage_copy(folder: Path, work: Path) -> Path:
    """The folder with stage's noindex: robots.txt replaced, the header added to .htaccess."""
    dst = work / "stage-root"
    shutil.copytree(folder, dst, symlinks=True)
    (dst / "robots.txt").write_text(NOINDEX_ROBOTS)
    ht = dst / ".htaccess"
    ht.write_text(NOINDEX_HTACCESS + (ht.read_text() if ht.is_file() else ""))
    return dst


@dataclass
class SyncResult:
    changed: list[str]   # uploaded (new or different content)
    deleted: list[str]
    lines: list[str]     # every itemized line


def parse_itemized(out: str) -> SyncResult:
    res = SyncResult([], [], [])
    for line in out.splitlines():
        m = ITEM.match(line)
        if not m:
            continue
        code, path = m.groups()
        res.lines.append(line)
        if code == "*deleting":
            res.deleted.append(path)
        elif code[0] in "<>" and code[1] == "f":
            res.changed.append(path)
    return res


class Remote:
    """rsync to the target: over SSH with the target's key, or into a local folder in tests."""

    def __init__(self, site: Site, target: str):
        self.test_root = os.environ.get("SITE_DEPLOY_TARGET_ROOT")
        if self.test_root:
            self.ssh = None
            return
        key = os.environ.get("SSH_KEY_FILE")
        if not key or not Path(key).is_file():
            secret = "SSH_PRIVATE_KEY" if target == "live" else "STAGE_SSH_PRIVATE_KEY"
            raise DeployError(f"no deploy key: the {secret} secret is not set on this repo "
                              "(kenseehart/host Sites workflow, step secrets)")
        self.host = site.ssh_host or os.environ.get("SSH_HOST")
        self.user = site.ssh_user or os.environ.get("SSH_USER")
        if not self.host or not self.user:
            raise DeployError("no SSH host/user: set static.ssh_host/ssh_user or the HOST_SSH_HOST/HOST_SSH_USER secrets")
        self.ssh = f"ssh -i {key} -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=accept-new"
        self.check_confined()

    def check_confined(self) -> None:
        """Refuse a key that can run a shell command: paths here are relative to an rrsync root.
        Only rrsync's own refusal proves that the key is confined; no answer proves nothing."""
        marker = "site-deploy-unconfined"
        proc = subprocess.run([*self.ssh.split(), f"{self.user}@{self.host}", f"echo {marker}"],
                              capture_output=True, text=True, timeout=120)
        if marker in proc.stdout:
            raise DeployError("this deploy key can run shell commands: it is not rrsync-confined, and "
                              "'.' would be the account's home. Re-run kenseehart/host's Sites workflow "
                              "(the site needs deploy_key: own)")
        if "does not run rsync" not in proc.stderr:
            raise DeployError(f"could not tell whether this deploy key is rrsync-confined (ssh exit {proc.returncode}: "
                              f"{proc.stderr.strip()[-300:] or 'no answer'}), so nothing was deployed; re-run this deploy")

    def dest(self, path: str) -> str:
        if self.ssh is None:
            d = Path(self.test_root) / path
            d.mkdir(parents=True, exist_ok=True)
            return f"{d}/"
        return f"{self.user}@{self.host}:{path}/"

    def read(self, path: str) -> str:
        """A file from the server."""
        with tempfile.TemporaryDirectory() as tmp:
            if self.ssh is None:
                return (Path(self.test_root) / path).read_text()
            proc = subprocess.run(["rsync", "-e", self.ssh, f"{self.user}@{self.host}:{path}", f"{tmp}/file"], capture_output=True, text=True)
            if proc.returncode != 0:
                raise DeployError(f"could not read {path} from the server: {proc.stderr.strip()[-300:]}")
            return (Path(tmp) / "file").read_text()

    def rsync(self, src: Path, path: str, extra: list[str]) -> subprocess.CompletedProcess:
        args = ["rsync", "-rlpcz", "--itemize-changes", "--stats", *extra]
        if self.ssh is not None:
            args += ["-e", self.ssh]
        return subprocess.run([*args, f"{src}/", self.dest(path)], capture_output=True, text=True)


def check_still_live(sha: str, remote: Remote) -> None:
    """What the agent published stands on the version that was live then. If another release or a rollback went live
    meanwhile (this run waited for it), deploying it would take that one back: refuse. A re-run of its own is fine."""
    base = git("rev-parse", f"{sha}^")
    live = json.loads(remote.read(LIVE_VERSION)).get("commit")
    if live not in (base, sha):
        raise DeployError(f"{sha[:12]} was published on top of {base[:12]}, but the live site is {str(live)[:12]} now: "
                          "another release came first. Nothing was deployed; press Publish again")


def sync(site: Site, target: str, folder: Folder, remote: Remote, src: Path, preview: bool,
         allow_mass_delete: bool) -> SyncResult:
    path = key_path(target, folder)
    base = ["--delete-after"]
    for rule in PROTECT:
        base += ["--filter", rule]
    for f in site.folders:   # a nested folder belongs to its own sync, never deleted by its parent's
        if f is not folder and (folder.remote == "." or f.remote.startswith(folder.remote + "/")):
            inner = f.remote if folder.remote == "." else f.remote[len(folder.remote) + 1:]
            base += ["--filter", f"P /{inner}/***"]
    for pattern in site.excludes:
        base += ["--exclude", pattern]
    dry = remote.rsync(src, path, [*base, "--dry-run"])
    if dry.returncode != 0:
        sys.stderr.write(dry.stderr)
        raise DeployError(f"rsync (dry run) failed with code {dry.returncode} for {path}")
    plan = parse_itemized(dry.stdout)
    m = STATS_FILES.search(dry.stdout)
    if not m:
        raise DeployError(f"rsync's --stats gave no file count for {path}")
    reg = re.search(r"reg: ([\d,]+)", m.group(1) or "")
    sources = int(reg.group(1).replace(",", "")) if reg else 0
    created = sum(1 for line in plan.lines if line[1:2] == "f" and line[2:5] == "+++")
    on_server = sources - created + len(plan.deleted)
    if (len(plan.deleted) >= MASS_DELETE_MIN and on_server and len(plan.deleted) > MASS_DELETE_SHARE * on_server
            and not allow_mass_delete):
        raise DeployError(f"{path}: would delete {len(plan.deleted)} of about {on_server} files on the server "
                          f"(over {MASS_DELETE_SHARE:.0%}). Check the build; if it is meant, run with "
                          "allow-mass-delete")
    print(f"{'preview' if preview else 'deploy'} {target}: {folder.local} -> {path}/ "
          f"({len(plan.changed)} upload(s), {len(plan.deleted)} deletion(s))", flush=True)
    sys.stdout.write("\n".join(plan.lines) + ("\n" if plan.lines else ""))
    if preview:
        return plan
    proc = remote.rsync(src, path, [*base, "--delay-updates"])
    if proc.returncode != 0:
        sys.stdout.write(proc.stdout)
        sys.stderr.write(proc.stderr)
        raise DeployError(f"rsync failed with code {proc.returncode} for {path}: the server may hold part of "
                          "this deploy; re-run it (the sync is repeatable) or deploy the previous tag")
    return parse_itemized(proc.stdout)


def verify(site: Site, target: str, folder: Folder, src: Path) -> None:
    """Read each verify file back from the origin (A2), bypassing Cloudflare, and compare bytes."""
    if not folder.verify or os.environ.get("SITE_DEPLOY_TARGET_ROOT"):
        return
    host = site.ssh_host or os.environ.get("SSH_HOST")
    ip = socket.gethostbyname(host)
    name = host_name(site, target)
    base = folder_url(site, target, folder)
    run_id = os.environ.get("GITHUB_RUN_ID", "local")
    for rel in folder.verify:
        local = src / rel
        if not local.is_file():
            raise DeployError(f"verify file {rel} is not in {folder.local}")
        url = f"{base}{rel}?deploy-check={run_id}"
        proc = subprocess.run(
            ["curl", "-sS", "--fail", "--max-time", "60", "--resolve", f"{name}:443:{ip}", url], capture_output=True)
        if proc.returncode != 0:
            raise DeployError(f"{url} (origin {ip}) failed: {proc.stderr.decode(errors='replace').strip()}"
                              + (" (a new stage name has no certificate until cPanel's AutoSSL issues one)"
                                 if target == "stage" else ""))
        want = local.read_bytes()
        if proc.stdout != want:
            raise DeployError(f"{url} from the origin is not the uploaded {rel} "
                              f"({len(proc.stdout)} bytes served, {len(want)} uploaded): the upload did not land")
        print(f"verified {url} ({len(want)} bytes, origin {ip})", flush=True)


def cloudflare(method: str, path: str, token: str, body: dict | None = None) -> dict:
    req = urllib.request.Request(
        f"https://api.cloudflare.com/client/v4{path}", method=method,
        data=json.dumps(body).encode() if body is not None else None,
        headers={"Authorization": f"Bearer {token}", "Content-Type": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            data = json.load(r)
    except urllib.error.HTTPError as e:
        raise DeployError(f"Cloudflare {method} {path}: HTTP {e.code} {e.read().decode(errors='replace')[:300]}")
    if not data.get("success"):
        raise DeployError(f"Cloudflare {method} {path}: {data.get('errors')}")
    return data


def purge_urls(site: Site, changed: list[tuple[Folder, str]]) -> list[str] | None:
    """The URLs to purge for these changed files, or None when there are too many (purge the zone)."""
    urls = set()
    for folder, rel in changed:
        url = folder_url(site, "live", folder) + rel
        urls.add(url)
        if url.endswith("/index.html"):
            urls.add(url[: -len("index.html")])
        if rel in (".htaccess", "robots.txt"):
            return None    # rules that change how other URLs answer
    return sorted(urls) if len(urls) <= PURGE_URL_LIMIT else None


def purge(site: Site, changed: list[tuple[Folder, str]], deleted: list[tuple[Folder, str]]) -> None:
    token = os.environ.get("CLOUDFLARE_API_TOKEN")
    if not token:
        raise DeployError(f"{site.domain} is proxied but no Cloudflare token was given: the site changed and "
                          "Cloudflare may serve the old files. Set the CLOUDFLARE_PURGE_TOKEN secret (Zone > Cache "
                          "Purge) and re-run")
    zone = os.environ.get("CLOUDFLARE_ZONE_ID")
    if not zone:
        found = cloudflare("GET", f"/zones?name={site.domain}", token)["result"]
        if len(found) != 1:
            raise DeployError(f"Cloudflare zone {site.domain}: found {len(found)} zones; set CLOUDFLARE_ZONE_ID")
        zone = found[0]["id"]
    urls = purge_urls(site, changed + deleted)
    body = {"files": urls} if urls is not None else {"purge_everything": True}
    cloudflare("POST", f"/zones/{zone}/purge_cache", token, body)
    print(f"purged Cloudflare's cache for {site.domain}: "
          f"{'everything' if urls is None else ', '.join(urls)}", flush=True)


def set_stage_status(sha: str, state: str, description: str) -> None:
    repo = os.environ.get("GITHUB_REPOSITORY")
    if not repo or os.environ.get("SITE_DEPLOY_TARGET_ROOT"):
        return
    run_url = f"{os.environ.get('GITHUB_SERVER_URL', 'https://github.com')}/{repo}/actions/runs/{os.environ.get('GITHUB_RUN_ID', '')}"
    github("POST", f"/repos/{repo}/statuses/{sha}",
           {"state": state, "context": STATUS_CONTEXT, "description": description[:140], "target_url": run_url})


def summary(text: str) -> None:
    path = os.environ.get("GITHUB_STEP_SUMMARY")
    if path:
        with open(path, "a") as f:
            f.write(text + "\n")


def deploy(manifest: Path, target: str, preview: bool, allow_mass_delete: bool) -> int:
    """Returns the number of files changed (or that would change)."""
    site = load_site(manifest)
    top = Path(git("rev-parse", "--show-toplevel")) if target == "live" and os.environ.get("CONTENT_RELEASES") == "true" else None
    sha = check_ref(target, preview, [f.local.relative_to(top).as_posix() for f in site.folders] if top else [])
    for folder in site.folders:
        if not folder.local.is_dir():
            raise DeployError(f"local folder not found: {folder.local}")
        if not sent_files(folder.local, site.excludes):
            raise DeployError(f"{folder.local} is empty (or everything in it is excluded): refusing to deploy "
                              "nothing, which would delete what the server has")
        bad = lfs_pointers(folder.local, site.excludes)
        if bad:
            raise DeployError(f"Git LFS pointers, not content (check out with lfs: true): {', '.join(bad[:10])}")
    remote = Remote(site, target)
    if top and not preview and not os.environ.get("ROLLBACK_TAG") and not on_main(sha):
        check_still_live(sha, remote)
    changed: list[tuple[Folder, str]] = []
    deleted: list[tuple[Folder, str]] = []
    synced: list[tuple[Folder, Path]] = []
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        root_in_folders = any(f.remote == "." for f in site.folders)
        for folder in site.folders:
            src = folder.local
            if target == "stage" and folder.remote == ".":
                src = stage_copy(folder.local, work)
            res = sync(site, target, folder, remote, src, preview, allow_mass_delete)
            changed += [(folder, p) for p in res.changed]
            deleted += [(folder, p) for p in res.deleted]
            synced.append((folder, src))
            summary(f"### {'preview ' if preview else ''}{target} {host_name(site, target)} "
                    f"{key_path(target, folder)}/: {len(res.changed)} upload(s), {len(res.deleted)} deletion(s)")
            if res.lines:
                summary("```\n" + "\n".join(res.lines[:300]) + "\n```")
        if target == "stage" and not root_in_folders:
            # No folder owns stage's docroot: put its noindex files there, deleting nothing.
            noindex = work / "noindex"
            noindex.mkdir()
            (noindex / "robots.txt").write_text(NOINDEX_ROBOTS)
            (noindex / ".htaccess").write_text(NOINDEX_HTACCESS)
            extra = ["--dry-run"] if preview else []
            proc = remote.rsync(noindex, STAGE_PUBLIC, extra)
            if proc.returncode != 0:
                sys.stderr.write(proc.stderr)
                raise DeployError(f"rsync of stage's noindex files failed with code {proc.returncode}")
        total = len(changed) + len(deleted)
        if not preview:
            if target == "live" and site.proxied and total:
                purge(site, changed, deleted)
            for folder, src in synced:
                verify(site, target, folder, src)
            if target == "stage":
                set_stage_status(sha, "success", f"stage.{site.domain}: {total} file(s) changed")
    return total


def newest_passed(limit: int = 300) -> str:
    """The newest commit of main whose stage deploy passed. A commit with no stage status had no site
    change (the workflow's paths filter) and is passed over; a failed or running one stops the search."""
    repo = os.environ["GITHUB_REPOSITORY"]
    run(["git", "fetch", "--quiet", "--no-tags", "origin", "+refs/heads/main:refs/remotes/origin/main"])
    for sha in git("rev-list", "--first-parent", f"--max-count={limit}", "refs/remotes/origin/main").split():
        statuses = github("GET", f"/repos/{repo}/commits/{sha}/statuses?per_page=100")
        state = next((s.get("state") for s in statuses if s.get("context") == STATUS_CONTEXT), None)
        if state == "success":
            return sha
        if state is not None:
            raise DeployError(f"main's commit {sha[:12]} has stage deploy {state}: fix main (or wait for its stage "
                              "deploy) before a release")
    raise DeployError(f"none of main's last {limit} commits passed a stage deploy: push to main first")


def plan(event: str, ref: str, mode: str, tag: str) -> dict:
    """What this run does: target, preview, release, rollback tag, and the commit to check out."""
    if event == "push" and ref == "refs/heads/main":
        return {"target": "stage", "preview": "false", "release": "false", "tag": "", "sha": ""}
    if event == "push" and ref.startswith("refs/tags/deploy-"):
        return {"target": "live", "preview": "false", "release": "false", "tag": "", "sha": ""}
    if event != "workflow_dispatch":
        raise DeployError(f"nothing to deploy for a {event} of {ref!r}: main deploys stage, a deploy-* tag live")
    if mode == "stage":
        if ref != "refs/heads/main":
            raise DeployError(f"stage deploys only main; this run is on {ref!r}")
        return {"target": "stage", "preview": "false", "release": "false", "tag": "", "sha": ""}
    if mode in ("release", "preview"):
        if tag:
            raise DeployError(f"mode {mode} takes no tag (a tag is for rollback)")
        return {"target": "live", "preview": "true" if mode == "preview" else "false",
                "release": "true" if mode == "release" else "false", "tag": "", "sha": newest_passed()}
    if mode == "rollback":
        if not tag.startswith("deploy-"):
            raise DeployError(f"rollback needs the deploy-* tag to go back to, not {tag!r}")
        if subprocess.run(["git", "fetch", "--quiet", "origin", f"+refs/tags/{tag}:refs/tags/{tag}"]).returncode != 0:
            raise DeployError(f"there is no tag {tag} on the repo")
        return {"target": "live", "preview": "false", "release": "false", "tag": tag,
                "sha": git("rev-parse", f"refs/tags/{tag}^{{commit}}")}
    raise DeployError(f"mode is {mode!r}: it is release, preview, rollback or stage")


def make_release_tag() -> str:
    """Tag HEAD deploy-YYYYMMDD-HHMM (UTC) and push it. Never moves or reuses a tag."""
    tag = "deploy-" + time.strftime("%Y%m%d-%H%M", time.gmtime())
    if git("ls-remote", "--tags", "origin", f"refs/tags/{tag}"):
        raise DeployError(f"{tag} exists already (a release this minute): wait a minute and run Release again")
    run(["git", "-c", "user.name=site-deploy", "-c", "user.email=site-deploy@users.noreply.github.com",
         "tag", "-a", tag, "-m", f"Release by {os.environ.get('GITHUB_ACTOR', 'site-deploy')}"])
    run(["git", "push", "--quiet", "origin", f"refs/tags/{tag}"])
    print(f"tagged {git('rev-parse', 'HEAD')[:12]} {tag}", flush=True)
    return tag


def outputs(values: dict) -> None:
    out = os.environ.get("GITHUB_OUTPUT")
    if out:
        with open(out, "a") as f:
            for k, v in values.items():
                f.write(f"{k}={v}\n")


def main(argv: list[str]) -> int:
    try:
        if argv[:1] == ["plan"]:
            if len(argv) != 1:
                raise DeployError("plan takes no arguments (it reads GITHUB_EVENT_NAME, GITHUB_REF, MODE, TAG)")
            p = plan(os.environ.get("GITHUB_EVENT_NAME", ""), os.environ.get("GITHUB_REF", ""),
                     os.environ.get("MODE", ""), os.environ.get("TAG", "").strip())
            if p["sha"]:
                run(["git", "checkout", "--quiet", "--detach", p["sha"]])
            outputs(p)
            print(f"plan: {p}", flush=True)
            return 0
        args = [a for a in argv if not a.startswith("--")]
        flags = {a for a in argv if a.startswith("--")}
        target = next((f.split("=", 1)[1] for f in flags if f.startswith("--target=")), None)
        if len(args) != 1 or target not in ("stage", "live") or flags - {
                "--preview", "--allow-mass-delete", "--release", f"--target={target}"}:
            print(__doc__, file=sys.stderr)
            return 2
        if "--release" in flags:
            if target != "live" or "--preview" in flags:
                raise DeployError("--release is for a live deploy, not a preview")
            os.environ["ROLLBACK_TAG"] = make_release_tag()
        total = deploy(Path(args[0]), target, "--preview" in flags, "--allow-mass-delete" in flags)
        outputs({"changes": total})
    except (DeployError, OSError, subprocess.CalledProcessError, subprocess.TimeoutExpired) as e:
        print(f"::error::{e}", flush=True)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
