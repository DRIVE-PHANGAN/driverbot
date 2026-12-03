#!/usr/bin/env python3
"""Package reviewed prepared ARM runtime bytes. No extraction or deployment."""
import argparse
import gzip
import hashlib
import io
import json
import os
import platform
from pathlib import Path, PurePosixPath
import posixpath
import re
import stat
import subprocess
import tarfile

DEPENDENCIES = ("backend/vendor/", "bot/node_modules/")
SECRET = re.compile(
    rb"-----BEGIN (?:RSA |EC |OPENSSH |ENCRYPTED )?PRIVATE KEY-----"
    rb"|AIza[A-Za-z0-9_-]{35}|\b(?:AKIA|ASIA)[A-Z0-9]{16}\b"
    rb"|\b(?:ghp|github_pat)_[A-Za-z0-9_]{20,}\b"
    rb"|\b[0-9]{6,12}:[A-Za-z0-9_-]{30,}\b"
)
PRIVATE_SUFFIXES = (".sql", ".dump", ".backup", ".sql.gz", ".dump.gz", ".backup.gz",
                    ".key", ".p12", ".pfx", ".sqlite", ".sqlite3", ".db")
PRIVATE_NAMES = {".git", ".ssh", "auth.json", ".npmrc", "id_rsa", "id_ed25519"}


def digest(body):
    return hashlib.sha256(body).hexdigest()


def canonical_json(value):
    return (json.dumps(value, sort_keys=True, indent=2, ensure_ascii=True) + "\n").encode()


def safe_path(name):
    if (not isinstance(name, str) or not name or "\\" in name or ":" in name
            or any(ord(char) < 32 or ord(char) == 127 for char in name)
            or name.startswith("/") or any(part in {"", ".", ".."} for part in name.split("/"))):
        raise ValueError("Unsafe artifact path")
    return PurePosixPath(name)


def check_name(name):
    path = safe_path(name)
    if (any(part.lower() in PRIVATE_NAMES or part.lower().startswith(".env") for part in path.parts)
            or name.startswith(("backend/storage/", "backend/bootstrap/cache/", "backend/tests/", "bot/tests/"))
            or name.lower().endswith(PRIVATE_SUFFIXES)):
        raise ValueError("Private/mutable artifact path: " + name)


def check_body(name, body, policy):
    if SECRET.search(body):
        raise ValueError("Credential-shaped content: " + name)
    if name.lower().endswith(".pem"):
        allowed = {entry["path"]: entry["sha256"] for entry in policy["public_certificates"]}
        if (not name.startswith(DEPENDENCIES) or allowed.get(name) != digest(body)
                or b"-----BEGIN CERTIFICATE-----" not in body
                or b"-----END CERTIFICATE-----" not in body):
            raise ValueError("Unreviewed certificate: " + name)
    if (name.lower().endswith((".exe", ".dll", ".dylib"))
            or body.startswith((b"MZ", b"\xcf\xfa\xed\xfe", b"\xfe\xed\xfa\xcf",
                                b"\xca\xfe\xba\xbe", b"\xbe\xba\xfe\xca"))):
        raise ValueError("Non-Linux executable: " + name)
    if name.endswith(".node") and not body.startswith(b"\x7fELF"):
        raise ValueError("Native module is not ELF: " + name)
    if body.startswith(b"\x7fELF"):
        if (len(body) < 20 or body[4:6] != b"\x02\x01"
                or int.from_bytes(body[18:20], "little") != 183):
            raise ValueError("Native executable is not ARM64: " + name)


def internal_link(name, target, names):
    """Preserve package-bin semantics; never flatten code into a different dirname."""
    safe_path(name)
    if (not isinstance(target, str) or not target or target.startswith("/")
            or "\\" in target or ":" in target or any(ord(c) < 32 for c in target)):
        raise ValueError("Unsafe dependency symlink")
    resolved = posixpath.normpath(posixpath.join(posixpath.dirname(name), target))
    safe_path(resolved)
    dependency = next((root for root in DEPENDENCIES if name.startswith(root)), None)
    if dependency is None or not resolved.startswith(dependency) or resolved not in names:
        raise ValueError("Dependency symlink escaped or has no packaged target")
    return resolved


def run(root, *args):
    return subprocess.check_output(args, cwd=root).decode("utf-8").strip()


def select(root, policy, commit):
    rows = subprocess.check_output(["git", "ls-tree", "-r", "-z", commit], cwd=root).split(b"\0")
    selected = {}
    for row in filter(None, rows):
        meta, raw_name = row.split(b"\t", 1)
        mode, kind, _ = meta.decode().split()
        name = raw_name.decode("utf-8")
        if (name in policy["source_files"] or name.startswith(tuple(policy["source_roots"]))):
            if name.startswith(tuple(policy["generated_roots"])) or name.endswith("/.gitignore"):
                continue
            if kind != "blob" or mode not in {"100644", "100755"}:
                raise ValueError("Source must be regular tracked files: " + name)
            selected[name] = 0o755 if mode == "100755" else 0o644
    changed = set(run(root, "git", "diff", "--name-only", commit).splitlines())
    if changed.intersection(selected):
        raise ValueError("Tracked runtime source differs from reviewed commit")
    for prefix in policy["generated_roots"]:
        directory = root / prefix
        if directory.is_symlink() or not directory.is_dir():
            raise ValueError("Generated root absent or linked: " + prefix)
        for directory_name, dirs, files in os.walk(directory, followlinks=False):
            for entry in dirs + files:
                path = Path(directory_name) / entry
                if path.is_symlink() or path.is_file():
                    name = path.relative_to(root).as_posix()
                    if excluded_dependency_file(name, path, policy):
                        continue
                    selected[name] = 0o755 if path.stat().st_mode & 0o111 else 0o644
                elif not path.is_dir():
                    raise ValueError("Unsupported generated file type")
    for name in policy["required_files"]:
        if name not in selected:
            raise ValueError("Required runtime file absent: " + name)
    return selected


def excluded_dependency_file(name, path, policy):
    exceptions = {entry["path"]: entry for entry in policy["excluded_dependency_files"]}
    if name not in exceptions:
        return False
    expected = exceptions[name]
    if (not name.startswith(DEPENDENCIES) or not name.endswith((".md", ".d.ts"))
            or path.is_symlink() or not path.is_file()
            or digest(path.read_bytes()) != expected["sha256"]):
        raise ValueError("Reviewed non-runtime dependency exclusion changed: " + name)
    return True


def production_dependencies(root):
    lock = json.loads((root / "backend/composer.lock").read_text(encoding="utf-8"))
    installed = json.loads((root / "backend/vendor/composer/installed.json").read_text(encoding="utf-8"))
    if installed.get("dev") is not False or installed.get("dev-package-names"):
        raise ValueError("Composer development dependencies present")
    expected = {p["name"]: p["version"] for p in lock["packages"]}
    actual = {p["name"]: p["version"] for p in installed["packages"]}
    if expected != actual:
        raise ValueError("Production Composer install does not match lock")
    npm_lock = json.loads((root / "bot/package-lock.json").read_text(encoding="utf-8"))
    npm_installed = json.loads((root / "bot/node_modules/.package-lock.json").read_text(encoding="utf-8"))
    for name, package in npm_installed["packages"].items():
        if (not name.startswith("node_modules/") or package.get("dev")
                or name not in npm_lock["packages"]
                or package.get("version") != npm_lock["packages"][name].get("version")
                or package.get("integrity") != npm_lock["packages"][name].get("integrity")):
            raise ValueError("Unreviewed/development Node package: " + name)
    if (root / "bot/node_modules/nodemon").exists():
        raise ValueError("Development Node entry present")


def inventory(root, selected, policy):
    if len(selected) > policy["max_files"]:
        raise ValueError("Too many runtime files")
    result, total = {}, 0
    for name, mode in sorted(selected.items()):
        check_name(name)
        path = root / name
        # A source or generated parent must never redirect filesystem traversal.
        if any(parent.is_symlink() for parent in path.parents if parent != root and root in parent.parents):
            raise ValueError("Symlink ancestor: " + name)
        if path.is_symlink():
            target = os.readlink(path)
            resolved = internal_link(name, target, selected)
            if (root / resolved).is_symlink() or not (root / resolved).is_file():
                raise ValueError("Symlink target must be a regular packaged file")
            result[name] = {"type": "symlink", "target": target, "resolved": resolved, "mode": "0777"}
            continue
        if not path.is_file() or not stat.S_ISREG(path.stat().st_mode):
            raise ValueError("Runtime file is not regular")
        size = path.stat().st_size
        total += size
        if size > policy["max_file_bytes"] or total > policy["max_total_bytes"]:
            raise ValueError("Runtime size limit exceeded")
        body = path.read_bytes()
        check_body(name, body, policy)
        result[name] = {"type": "file", "bytes": len(body), "sha256": digest(body), "mode": f"{mode:04o}"}
    return result


def verify_graph(root, items, manifest_sha, graph):
    manifest_name = "backend/public/build/manifest.json"
    if items[manifest_name]["sha256"] != manifest_sha or graph["manifest_sha256"] != manifest_sha:
        raise ValueError("Reviewed manifest mismatch")
    manifest = json.loads((root / manifest_name).read_text(encoding="utf-8"))
    references = set()
    for entry in manifest.values():
        for name in [entry["file"], *entry.get("css", []), *entry.get("assets", [])]:
            safe_path(name)
            references.add("build/" + name)
        for key in [*entry.get("imports", []), *entry.get("dynamicImports", [])]:
            if key not in manifest:
                raise ValueError("Missing compiled import")
    graph_names = set()
    for row in graph["artifacts"]:
        safe_path(row["path"])
        name = "backend/public/" + row["path"]
        if (name not in items or items[name]["type"] != "file"
                or items[name]["sha256"] != row["sha256"] or items[name]["bytes"] != row["bytes"]):
            raise ValueError("Build graph file absent or changed")
        graph_names.add(row["path"])
    if not references.issubset(graph_names):
        raise ValueError("Incomplete compiled graph receipt")


def write_archive(root, items, output, epoch):
    """Canonical gzip + sorted PAX tar: metadata never depends on runner or run ID."""
    with output.open("xb") as target:
        with gzip.GzipFile(fileobj=target, mode="wb", filename="", mtime=0) as compressed:
            with tarfile.open(fileobj=compressed, mode="w", format=tarfile.PAX_FORMAT) as archive:
                for name, row in sorted(items.items()):
                    entry = tarfile.TarInfo(name)
                    entry.uid = entry.gid = 0
                    entry.uname = entry.gname = ""
                    entry.mtime = epoch
                    entry.mode = int(row["mode"], 8)
                    if row["type"] == "symlink":
                        entry.type = tarfile.SYMTYPE
                        entry.linkname = row["target"]
                        archive.addfile(entry)
                    else:
                        body = (root / name).read_bytes()
                        if digest(body) != row["sha256"]:
                            raise ValueError("Runtime changed while packaging")
                        entry.size = len(body)
                        archive.addfile(entry, io.BytesIO(body))
    return digest(output.read_bytes())


def package(root, output, commit, tag, manifest_sha, run_id):
    root, output = root.resolve(strict=True), output.resolve()
    if platform.system() != "Linux" or platform.machine() != "aarch64":
        raise ValueError("Production packaging requires a native Linux ARM64 runner")
    if output == root or root in output.parents or output.exists():
        raise ValueError("Output must be a new directory outside the source checkout")
    if (not re.fullmatch(r"[a-f0-9]{40}", commit) or not re.fullmatch(r"release-[0-9]{8}\.[0-9]+", tag)
            or not re.fullmatch(r"[a-f0-9]{64}", manifest_sha) or not re.fullmatch(r"[0-9]+-[0-9]+", run_id)):
        raise ValueError("Invalid reviewed release identity")
    if run(root, "git", "rev-parse", "HEAD") != commit or run(root, "git", "rev-parse", tag + "^{commit}") != commit:
        raise ValueError("Reviewed tag and checkout differ")
    policy_bytes = (root / "deploy/artifact/runtime-policy.json").read_bytes()
    policy = json.loads(policy_bytes)
    production_dependencies(root)
    selected = select(root, policy, commit)
    items = inventory(root, selected, policy)
    graph = json.loads(run(root, "node", str(root / "scripts/check-build-graph.cjs")))
    verify_graph(root, items, manifest_sha, graph)
    epoch = int(run(root, "git", "show", "-s", "--format=%ct", commit))
    output.mkdir(parents=True, exist_ok=False)
    archive_path = output / "runtime.tar.gz"
    archive_sha = write_archive(root, items, archive_path, epoch)
    # A second byte-for-byte packing detects metadata/order mistakes before upload.
    duplicate = output / "repeatability.tar.gz"
    if write_archive(root, items, duplicate, epoch) != archive_sha:
        raise ValueError("Archive is not repeatable")
    duplicate.unlink()
    receipt = {
        "format": "phangan-runtime-artifact-v1", "repository": "DRIVE-PHANGAN/driverbot",
        "commit": commit, "tag": tag, "run_id_attempt": run_id, "architecture": "aarch64",
        "source_epoch": epoch, "policy_sha256": digest(policy_bytes),
        "toolchain": {"python": platform.python_version(), "node": run(root, "node", "--version"),
                      "php": run(root, "php", "-r", "echo PHP_VERSION;"),
                      "composer": run(root, "composer", "--version", "--no-ansi")},
        "packer_sha256": digest(Path(__file__).read_bytes()),
        "excluded_dependency_files": [entry for entry in policy["excluded_dependency_files"]
                                      if (root / entry["path"]).is_file()],
        "archive": {"name": archive_path.name, "sha256": archive_sha, "bytes": archive_path.stat().st_size},
        "locks": {name: digest((root / name).read_bytes()) for name in
                  ["backend/composer.lock", "backend/package-lock.json", "bot/package-lock.json"]},
        "manifest_sha256": manifest_sha, "files": items, "file_count": len(items),
        "build_graph_sha256": digest(canonical_json(graph)), "repeatable_archive": True,
        "activation_authorized": False,
    }
    (output / "receipt.json").write_bytes(canonical_json(receipt))
    (output / "build-graph.json").write_bytes(canonical_json(graph))
    (output / "SHA256SUMS").write_text(
        "".join(f"{digest((output / name).read_bytes())}  {name}\n"
                for name in ["runtime.tar.gz", "receipt.json", "build-graph.json"]), encoding="ascii")
    return {"archive_sha256": archive_sha, "file_count": len(items), "activation_authorized": False}


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--commit", required=True)
    parser.add_argument("--tag", required=True)
    parser.add_argument("--manifest-sha256", required=True)
    parser.add_argument("--run-id-attempt", required=True)
    args = parser.parse_args()
    print(json.dumps(package(args.root, args.output, args.commit, args.tag,
                             args.manifest_sha256, args.run_id_attempt)))
