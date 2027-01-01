"""Tests for site_deploy.py: python3 -m pytest web/site-deploy (needs rsync, git and PyYAML)."""
import os
import subprocess
import sys
import time
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).parent))
import site_deploy as sd  # noqa: E402


def make_site(tmp: Path, manifest: str, files: dict) -> Path:
    for rel, text in files.items():
        p = tmp / rel
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(text)
    (tmp / "host.yaml").write_text(manifest)
    return tmp / "host.yaml"


BASIC = """domain: example.com
static:
  local: site
  remote: .
  excludes: [".DS_Store"]
"""

FOLDERS = """domain: example.com
static:
  local: a
  remote: y
  extra_folders:
    - {local: b, remote: mudcrack}
"""


@pytest.fixture
def server(tmp_path, monkeypatch):
    root = tmp_path / "server"
    monkeypatch.setenv("SITE_DEPLOY_TARGET_ROOT", str(root))
    monkeypatch.setattr(sd, "check_ref", lambda *a: "0" * 40)
    return root


def test_fresh_mtimes_change_nothing(tmp_path, server):
    m = make_site(tmp_path / "repo", BASIC, {"site/index.html": "hi", "site/a/b.js": "x"})
    assert sd.deploy(m, "live", False, False) == 2
    served = server / "index.html"
    before = (served.stat().st_ino, served.stat().st_mtime_ns)
    time.sleep(1.1)
    for p in (tmp_path / "repo/site").rglob("*"):
        os.utime(p)  # what a fresh checkout does
    assert sd.deploy(m, "live", False, False) == 0
    assert (served.stat().st_ino, served.stat().st_mtime_ns) == before


def test_change_delete_preview_and_protect(tmp_path, server):
    m = make_site(tmp_path / "repo", BASIC, {"site/index.html": "hi", "site/old.html": "o"})
    sd.deploy(m, "live", False, False)
    for rel in (".well-known/acme", "error_log", ".user.ini", "php.ini", "cgi-bin/x"):
        (server / rel).parent.mkdir(parents=True, exist_ok=True)
        (server / rel).write_text("host's")
    (tmp_path / "repo/site/old.html").unlink()
    (tmp_path / "repo/site/index.html").write_text("new")
    assert sd.deploy(m, "live", True, False) == 2          # preview: counted, nothing changed
    assert (server / "index.html").read_text() == "hi" and (server / "old.html").exists()
    assert sd.deploy(m, "live", False, False) == 2
    assert (server / "index.html").read_text() == "new" and not (server / "old.html").exists()
    for rel in (".well-known/acme", "error_log", ".user.ini", "php.ini", "cgi-bin/x"):
        assert (server / rel).read_text() == "host's"


def test_stage_goes_to_public_with_noindex(tmp_path, server):
    m = make_site(tmp_path / "repo", BASIC, {"site/index.html": "hi", "site/.htaccess": "RewriteEngine On\n",
                                             "site/robots.txt": "User-agent: *\nAllow: /\n"})
    sd.deploy(m, "stage", False, False)
    pub = server / "public"
    assert (pub / "index.html").read_text() == "hi"
    assert (pub / "robots.txt").read_text() == sd.NOINDEX_ROBOTS
    ht = (pub / ".htaccess").read_text()
    assert ht.startswith(sd.NOINDEX_HTACCESS) and ht.endswith("RewriteEngine On\n")
    assert (tmp_path / "repo/site/robots.txt").read_text().endswith("Allow: /\n")   # the repo is untouched
    (server / "hinarios-data").mkdir()                       # stage's own data, beside its docroot
    (server / "hinarios-data/x.json").write_text("{}")
    assert sd.deploy(m, "stage", False, False) == 0          # stable: the noindex copy changes nothing
    assert (server / "hinarios-data/x.json").exists()


def test_folders_and_stage_root_noindex(tmp_path, server):
    m = make_site(tmp_path / "repo", FOLDERS, {"a/index.html": "y", "b/index.html": "m"})
    sd.deploy(m, "stage", False, False)
    assert (server / "public/y/index.html").read_text() == "y"
    assert (server / "public/mudcrack/index.html").read_text() == "m"
    assert (server / "public/robots.txt").read_text() == sd.NOINDEX_ROBOTS
    sd.deploy(m, "live", False, False)
    assert (server / "y/index.html").exists() and not (server / "robots.txt").exists()


def test_nested_folder_is_not_deleted_by_parent(tmp_path, server):
    nested = """domain: example.com
static:
  local: site
  remote: .
  extra_folders:
    - {local: app, remote: app}
"""
    m = make_site(tmp_path / "repo", nested, {"site/index.html": "root", "app/index.html": "app"})
    sd.deploy(m, "live", False, False)
    assert sd.deploy(m, "live", False, False) == 0
    assert (server / "app/index.html").read_text() == "app"


def test_mass_delete_refused_unless_allowed(tmp_path, server):
    files = {f"site/p{i}.html": str(i) for i in range(40)}
    files["site/index.html"] = "hi"
    m = make_site(tmp_path / "repo", BASIC, files)
    sd.deploy(m, "live", False, False)
    for i in range(30):
        (tmp_path / f"repo/site/p{i}.html").unlink()
    with pytest.raises(sd.DeployError, match="would delete 30"):
        sd.deploy(m, "live", False, False)
    assert (server / "p0.html").exists()                    # refused before anything changed
    assert sd.deploy(m, "live", False, True) == 30


def test_refusals(tmp_path, server):
    m = make_site(tmp_path / "e", BASIC, {"site/.keep": ""})
    (tmp_path / "e/site/.keep").unlink()
    with pytest.raises(sd.DeployError, match="empty"):
        sd.deploy(m, "live", False, False)
    m = make_site(tmp_path / "l", BASIC, {"site/index.html": "hi",
                                         "site/big.png": "version https://git-lfs.github.com/spec/v1\noid sha256:ab\n"})
    with pytest.raises(sd.DeployError, match="LFS"):
        sd.deploy(m, "live", False, False)
    # An excluded pointer is never uploaded, so it does not stop the deploy.
    assert sd.lfs_pointers(tmp_path / "l/site", ["*.png"]) == []
    assert sd.lfs_pointers(tmp_path / "l/site") == ["big.png"]
    m = make_site(tmp_path / "x", BASIC, {"site/.DS_Store": "only what the excludes skip"})
    with pytest.raises(sd.DeployError, match="empty"):
        sd.deploy(m, "live", False, False)
    with pytest.raises(sd.DeployError, match="local"):
        sd.load_site(make_site(tmp_path / "n", BASIC.replace("local: site", "local: ''"), {"site/index.html": "hi"}))
    for bad in ("~/example.com", "/home/zillions/example.com", "../other", "a b", "", " ", None, "/", "~", "..",
                "./.", "./y", "y/.", "y//z", "y/../z"):
        with pytest.raises(sd.DeployError):
            sd.clean_remote(bad)
    assert sd.clean_remote("./") == "." and sd.clean_remote("y/") == "y"
    old = make_site(tmp_path / "r", BASIC + "release: tag\n", {"site/index.html": "hi"})
    with pytest.raises(sd.DeployError, match="release"):
        sd.load_site(old)


@pytest.mark.parametrize("out, err, code, why", [
    ("", "rrsync error: SSH_ORIGINAL_COMMAND does not run rsync", 1, None),       # what a confined key answers
    ("site-deploy-unconfined\n", "", 0, "can run shell commands"),
    ("", "ssh: connect to host h port 22: Connection timed out", 255, "could not tell"),
    ("", "", 255, "could not tell"),
])
def test_only_a_confined_key_deploys(tmp_path, monkeypatch, out, err, code, why):
    """Only rrsync's own refusal passes the check; no answer at all does not."""
    monkeypatch.delenv("SITE_DEPLOY_TARGET_ROOT", raising=False)
    (tmp_path / "key").write_text("k")
    monkeypatch.setenv("SSH_KEY_FILE", str(tmp_path / "key"))
    monkeypatch.setattr(sd.subprocess, "run", lambda cmd, **kw: subprocess.CompletedProcess(cmd, code, out, err))
    site = sd.Site("example.com", False, "h", "u", [])
    if why is None:
        sd.Remote(site, "live")
    else:
        with pytest.raises(sd.DeployError, match=why):
            sd.Remote(site, "live")


def test_purge_urls():
    site = sd.Site("example.com", True, None, None, [])
    root, y = sd.Folder(Path("."), ".", []), sd.Folder(Path("."), "y", [])
    assert sd.purge_urls(site, [(root, "index.html"), (y, "app.js")]) == [
        "https://example.com/", "https://example.com/index.html", "https://example.com/y/app.js"]
    assert sd.purge_urls(site, [(root, ".htaccess")]) is None
    assert sd.purge_urls(site, [(y, f"f{i}.js") for i in range(31)]) is None


def git(repo: Path, *args: str) -> str:
    return subprocess.run(["git", "-C", str(repo), *args], check=True, capture_output=True, text=True).stdout.strip()


def test_check_ref(tmp_path, monkeypatch):
    origin = tmp_path / "origin.git"
    subprocess.run(["git", "init", "-q", "--bare", "-b", "main", str(origin)], check=True)
    repo = tmp_path / "repo"
    subprocess.run(["git", "clone", "-q", str(origin), str(repo)], check=True)
    for k, v in {"user.name": "t", "user.email": "t@t"}.items():
        git(repo, "config", k, v)
    (repo / "f").write_text("1")
    git(repo, "add", "f")
    git(repo, "commit", "-qm", "one")
    git(repo, "push", "-q", "origin", "HEAD:main")
    git(repo, "tag", "deploy-20261213-1900")
    git(repo, "checkout", "-qb", "side")
    (repo / "f").write_text("2")
    git(repo, "commit", "-qam", "side")
    git(repo, "tag", "deploy-20261213-1901")
    monkeypatch.chdir(repo)
    passed = {"ok": True}
    monkeypatch.setattr(sd, "stage_passed", lambda sha: passed["ok"])
    monkeypatch.delenv("ROLLBACK_TAG", raising=False)

    git(repo, "checkout", "-q", "deploy-20261213-1900")
    monkeypatch.setenv("GITHUB_REF", "refs/heads/main")
    assert sd.check_ref("stage", False)
    with pytest.raises(sd.DeployError, match="deploy-"):
        sd.check_ref("live", False)                              # main itself never deploys live
    monkeypatch.setenv("GITHUB_REF", "refs/tags/deploy-20261213-1900")
    assert sd.check_ref("live", False) == git(repo, "rev-parse", "HEAD")
    with pytest.raises(sd.DeployError, match="only main"):
        sd.check_ref("stage", False)
    passed["ok"] = False
    with pytest.raises(sd.DeployError, match="no passed stage"):
        sd.check_ref("live", False)
    passed["ok"] = True
    git(repo, "checkout", "-q", "deploy-20261213-1901")
    monkeypatch.setenv("GITHUB_REF", "refs/tags/deploy-20261213-1901")
    with pytest.raises(sd.DeployError, match="not a commit of main"):
        sd.check_ref("live", False)
    monkeypatch.setenv("GITHUB_REF", "refs/heads/main")             # a rollback run: the tag is an input
    monkeypatch.setenv("ROLLBACK_TAG", "deploy-20261213-1900")
    with pytest.raises(sd.DeployError, match="checked out"):
        sd.check_ref("live", False)
    git(repo, "checkout", "-q", "deploy-20261213-1900")
    assert sd.check_ref("live", False)


def test_content_release(tmp_path, monkeypatch):
    """What the agent's Publish button tags goes live, and nothing that only looks like it."""
    origin = tmp_path / "origin.git"
    subprocess.run(["git", "init", "-q", "--bare", "-b", "main", str(origin)], check=True)
    repo = tmp_path / "repo"
    subprocess.run(["git", "clone", "-q", str(origin), str(repo)], check=True)
    for k, v in {"user.name": "t", "user.email": "t@t"}.items():
        git(repo, "config", k, v)

    def commit(msg, files):
        for rel, text in files.items():
            p = repo / rel
            p.parent.mkdir(parents=True, exist_ok=True)
            p.unlink() if text is None else p.write_text(text)
        git(repo, "add", "-A")
        git(repo, "commit", "-qm", msg)
        return git(repo, "rev-parse", "HEAD")

    live = commit("live", {"site/index.html": "1", "site/old.html": "o", "site/x.php": "1", "site/a b.html": "1", "host.yaml": "1"})
    commit("code, not released", {"site/x.php": "2", "site/theme.css": "2", "site/.htaccess": "2"})
    stage = commit("the agent's edits", {"site/index.html": "2", "site/old.html": None, "site/a b.html": "2"})
    git(repo, "push", "-q", "origin", "HEAD:main")
    monkeypatch.chdir(repo)
    monkeypatch.setenv("CONTENT_RELEASES", "true")
    monkeypatch.delenv("ROLLBACK_TAG", raising=False)
    failed = set()
    monkeypatch.setattr(sd, "stage_passed", lambda sha: sha not in failed)

    def check(msg, files, parent=live, tag=[0]):
        git(repo, "checkout", "-q", "--detach", parent)
        commit(msg, files)
        tag[0] += 1
        name = f"deploy-20270101-{tag[0]:04d}"
        git(repo, "tag", name)
        monkeypatch.setenv("GITHUB_REF", f"refs/tags/{name}")
        return sd.check_ref("live", False, ["site"])

    said = f"publish\n\n- index.html\n\nPublished-From: {stage}"
    edits = {"site/index.html": "2", "site/old.html": None, "site/a b.html": "2"}
    first = check(said, edits)
    assert first == git(repo, "rev-parse", "HEAD") and (repo / "site/x.php").read_text() == "1"      # the code stays as live has it
    git(repo, "checkout", "-q", "--detach", stage)
    later = commit("more edits", {"site/index.html": "3"})
    git(repo, "push", "-q", "origin", "HEAD:main")
    assert check(said.replace(stage, later), {"site/index.html": "3"}, parent=first)                  # on top of another one
    for why, msg, files in [
        ("not as they were on stage", said, {"site/index.html": "never on stage"}),
        ("not as they were on stage", said, {"site/new.html": "never on stage"}),
        ("only by a release", said, {"site/x.php": "2"}),
        ("only by a release", said, {"site/.htaccess": "2"}),
        ("not one of the site's files", said, {"host.yaml": "2"}),
        ("nor one that the site's agent", "just a commit", edits),
        ("not a commit of main with", said.replace(stage, first), edits),
    ]:
        with pytest.raises(sd.DeployError, match=why):
            check(msg, files)
    failed.add(stage)
    with pytest.raises(sd.DeployError, match="not a commit of main with"):
        check(said, edits)
    failed.clear()
    monkeypatch.setenv("CONTENT_RELEASES", "false")
    with pytest.raises(sd.DeployError, match="tag a commit of main"):
        check(said, edits)


def test_a_publish_never_takes_a_release_back(tmp_path, monkeypatch):
    """One that waited while another release or a rollback went live is refused; a rollback to it is not."""
    repo = tmp_path / "repo"
    m = make_site(repo, BASIC, {"site/index.html": "1", "site/webdev/lib/built.json": "{}"})
    subprocess.run(["git", "init", "-q", "-b", "main", str(repo)], check=True)
    for k, v in {"user.name": "t", "user.email": "t@t"}.items():
        git(repo, "config", k, v)
    for n in ("one", "two"):
        (repo / "site/index.html").write_text(n)
        git(repo, "add", "-A")
        git(repo, "commit", "-qm", n)
    base, sha = git(repo, "rev-parse", "HEAD^"), git(repo, "rev-parse", "HEAD")
    monkeypatch.chdir(repo)
    server = tmp_path / "server"
    monkeypatch.setenv("SITE_DEPLOY_TARGET_ROOT", str(server))
    monkeypatch.setenv("CONTENT_RELEASES", "true")
    monkeypatch.delenv("ROLLBACK_TAG", raising=False)
    monkeypatch.setattr(sd, "check_ref", lambda *a: sha)
    monkeypatch.setattr(sd, "on_main", lambda c: False)
    stamp = server / "webdev/lib/built.json"
    stamp.parent.mkdir(parents=True)
    stamp.write_text('{"commit": "' + "f" * 40 + '"}')
    with pytest.raises(sd.DeployError, match="another release came first"):
        sd.deploy(m, "live", False, False)
    assert not (server / "index.html").exists()
    for live in (base, sha):
        stamp.write_text('{"commit": "' + live + '"}')
        sd.deploy(m, "live", False, False)
        assert (server / "index.html").read_text() == "two"
    stamp.write_text('{"commit": "' + "f" * 40 + '"}')
    monkeypatch.setenv("ROLLBACK_TAG", "deploy-20270101-0001")
    sd.deploy(m, "live", False, False)


def test_main_arguments():
    assert sd.main(["host.yaml"]) == 2
    assert sd.main(["host.yaml", "--target=prod"]) == 2
    assert sd.main(["host.yaml", "--target=live", "--force"]) == 2


def test_plan(monkeypatch):
    monkeypatch.setattr(sd, "newest_passed", lambda limit=300: "a" * 40)
    assert sd.plan("push", "refs/heads/main", "", "")["target"] == "stage"
    assert sd.plan("push", "refs/tags/deploy-20261213-1900", "", "")["target"] == "live"
    with pytest.raises(sd.DeployError):
        sd.plan("push", "refs/heads/dev", "", "")
    with pytest.raises(sd.DeployError):
        sd.plan("push", "refs/tags/v1", "", "")
    r = sd.plan("workflow_dispatch", "refs/heads/main", "release", "")
    assert (r["target"], r["release"], r["preview"], r["sha"]) == ("live", "true", "false", "a" * 40)
    p = sd.plan("workflow_dispatch", "refs/heads/main", "preview", "")
    assert (p["target"], p["release"], p["preview"]) == ("live", "false", "true")
    assert sd.plan("workflow_dispatch", "refs/heads/main", "stage", "")["target"] == "stage"
    with pytest.raises(sd.DeployError):
        sd.plan("workflow_dispatch", "refs/heads/other", "stage", "")
    with pytest.raises(sd.DeployError, match="rollback needs"):
        sd.plan("workflow_dispatch", "refs/heads/main", "rollback", "v1")
    with pytest.raises(sd.DeployError, match="no tag"):
        sd.plan("workflow_dispatch", "refs/heads/main", "release", "deploy-x")
    with pytest.raises(sd.DeployError, match="mode is"):
        sd.plan("workflow_dispatch", "refs/heads/main", "", "")
