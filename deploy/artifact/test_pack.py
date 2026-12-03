"""Focused artifact safety/repeatability tests; no app boot or provider calls."""
import copy
import importlib.util
import json
import os
from pathlib import Path
import posixpath
import re
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch

SPEC = importlib.util.spec_from_file_location("artifact_pack", Path(__file__).with_name("pack.py"))
pack = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(pack)
POLICY = json.loads(Path(__file__).with_name("runtime-policy.json").read_text(encoding="utf-8"))


class PackagingTest(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory()
        self.addCleanup(self.temporary.cleanup)
        self.root = Path(self.temporary.name)

    def put(self, name, body=b"runtime"):
        path = self.root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(body)
        return path

    def test_path_aliases_and_private_files_are_rejected(self):
        for name in ["../secret", "/root/key", "a//b", "a/./b", "C:/key", "a\\b", "a/\x00b"]:
            with self.subTest(name=name), self.assertRaises(ValueError):
                pack.safe_path(name)
        for name in ["backend/.env", "bot/.env.example", "backend/storage/a", "backend/bootstrap/cache/config.php",
                     "bot/tests/a.js", "bot/auth.json", "bot/.npmrc", "backend/database/a.sql",
                     "backend/database/a.sqlite", "bot/.git/config"]:
            with self.subTest(name=name), self.assertRaises(ValueError):
                pack.check_name(name)

    def test_secret_markers_rejected_in_any_extension_including_allowlisted_pem(self):
        secret = b"-----BEGIN " + b"PRIVATE KEY-----"
        policy = copy.deepcopy(POLICY)
        policy["public_certificates"] = [{"path": "backend/vendor/ca.pem", "sha256": pack.digest(secret)}]
        for name in ["backend/vendor/data.bin", "backend/vendor/ca.pem", "backend/public/photo.png"]:
            with self.subTest(name=name), self.assertRaises(ValueError):
                pack.check_body(name, secret, policy)
        for body in [b"ghp_" + b"x" * 36, b"AKIA" + b"A" * 16, b"123456789:" + b"A" * 35]:
            with self.assertRaises(ValueError):
                pack.check_body("bot/node_modules/example.json", body, POLICY)

    def test_public_ca_requires_exact_reviewed_path_hash_and_certificate_shape(self):
        name, body = "backend/vendor/example/res/cacert.pem", b"-----BEGIN CERTIFICATE-----\nQUJD\n-----END CERTIFICATE-----\n"
        with self.assertRaises(ValueError):
            pack.check_body(name, body, POLICY)
        policy = copy.deepcopy(POLICY)
        policy["public_certificates"] = [{"path": name, "sha256": pack.digest(body)}]
        pack.check_body(name, body, policy)
        for bad_name, bad_body in [(name, body + b"\n"), ("backend/vendor/other.pem", body), ("backend/public/cacert.pem", body)]:
            with self.assertRaises(ValueError):
                pack.check_body(bad_name, bad_body, policy)

    def test_only_arm64_linux_native_modules_are_accepted(self):
        arm = b"\x7fELF\x02\x01" + bytes(12) + (183).to_bytes(2, "little")
        pack.check_body("bot/node_modules/test/addon.node", arm, POLICY)
        for name, body in [("bot/node_modules/test/addon.node", b"javascript"),
                           ("backend/vendor/native", arm[:18] + (62).to_bytes(2, "little")),
                           ("backend/vendor/win", b"MZ" + bytes(32)),
                           ("backend/vendor/osx", b"\xcf\xfa\xed\xfe" + bytes(32)),
                           ("backend/vendor/a.dll", b"text")]:
            with self.subTest(name=name), self.assertRaises(ValueError):
                pack.check_body(name, body, POLICY)

    def test_dependency_bin_links_keep_relative_target_and_reject_escape(self):
        names = {"bot/node_modules/.bin/tool", "bot/node_modules/tool/bin/cli.js"}
        self.assertEqual(pack.internal_link("bot/node_modules/.bin/tool", "../tool/bin/cli.js", names),
                         "bot/node_modules/tool/bin/cli.js")
        for name, target in [("bot/node_modules/.bin/tool", "../../../../backend/artisan"),
                             ("bot/node_modules/.bin/tool", "/tmp/tool"),
                             ("bot/node_modules/.bin/tool", "../missing"),
                             ("backend/public/link", "../../vendor/tool"),
                             ("bot/node_modules/.bin/tool", "..\\secret")]:
            with self.assertRaises(ValueError):
                pack.internal_link(name, target, names)

    def test_real_dependency_symlink_is_preserved_in_archive(self):
        target = self.put("bot/node_modules/tool/bin/cli.js", b"require('../lib');")
        link = self.root / "bot/node_modules/.bin/tool"
        link.parent.mkdir(parents=True)
        try:
            link.symlink_to("../tool/bin/cli.js")
        except OSError:
            if os.name == "nt":
                self.skipTest("Windows host does not permit symlinks; required on Linux packaging runner")
            raise
        rows = pack.inventory(self.root, {target.relative_to(self.root).as_posix(): 0o755,
                                        link.relative_to(self.root).as_posix(): 0o755}, POLICY)
        out = self.root / "result.tar.gz"
        pack.write_archive(self.root, rows, out, 123)
        with tarfile.open(out) as archive:
            self.assertTrue(archive.getmember("bot/node_modules/.bin/tool").issym())
            self.assertEqual(archive.getmember("bot/node_modules/.bin/tool").linkname, "../tool/bin/cli.js")
            self.assertEqual(archive.getmember("bot/node_modules/tool/bin/cli.js").mode, 0o755)

    def test_inventory_rejects_resource_limit_and_changed_runtime(self):
        self.put("backend/app/a.php", b"body")
        small = copy.deepcopy(POLICY)
        small["max_file_bytes"] = 2
        with self.assertRaises(ValueError):
            pack.inventory(self.root, {"backend/app/a.php": 0o644}, small)
        rows = pack.inventory(self.root, {"backend/app/a.php": 0o644}, POLICY)
        self.put("backend/app/a.php", b"changed")
        with self.assertRaises(ValueError):
            pack.write_archive(self.root, rows, self.root / "changed.tar.gz", 123)

    def test_archive_repeatability_and_exact_modes_and_bytes(self):
        self.put("backend/app/a.php", b"<?php echo 'A';\n")
        b = self.put("bot/index.js", b"console.log('B');\n")
        rows = pack.inventory(self.root, {"bot/index.js": 0o755, "backend/app/a.php": 0o644}, POLICY)
        first = self.root / "first.tar.gz"
        sha = pack.write_archive(self.root, rows, first, 12345)
        os.utime(b, (98765, 98765))
        second = self.root / "second.tar.gz"
        self.assertEqual(sha, pack.write_archive(self.root, dict(reversed(list(rows.items()))), second, 12345))
        self.assertEqual(first.read_bytes(), second.read_bytes())
        with tarfile.open(first) as archive:
            self.assertEqual(archive.getnames(), sorted(rows))
            for entry in archive:
                self.assertEqual((entry.uid, entry.gid, entry.uname, entry.gname, entry.mtime), (0, 0, "", "", 12345))
                self.assertEqual(archive.extractfile(entry).read(), (self.root / entry.name).read_bytes())
            self.assertEqual(archive.getmember("bot/index.js").mode, 0o755)

    def test_graph_requires_every_reference_and_matching_bytes(self):
        manifest = b'{"a":{"file":"a.js","imports":["b"]},"b":{"file":"b.js"}}'
        self.put("backend/public/build/manifest.json", manifest)
        self.put("backend/public/build/a.js", b"a")
        self.put("backend/public/build/b.js", b"b")
        rows = pack.inventory(self.root, {name: 0o644 for name in
                              ["backend/public/build/manifest.json", "backend/public/build/a.js", "backend/public/build/b.js"]}, POLICY)
        graph = {"manifest_sha256": pack.digest(manifest), "artifacts": [
            {"path": "build/a.js", "bytes": 1, "sha256": pack.digest(b"a")},
            {"path": "build/b.js", "bytes": 1, "sha256": pack.digest(b"b")}]}
        pack.verify_graph(self.root, rows, pack.digest(manifest), graph)
        for mutate in ["missing", "changed", "traversal", "manifest"]:
            wrong = copy.deepcopy(graph)
            if mutate == "missing":
                wrong["artifacts"].pop()
            elif mutate == "changed":
                wrong["artifacts"][0]["sha256"] = "0" * 64
            elif mutate == "traversal":
                wrong["artifacts"][0]["path"] = "../secret"
            else:
                wrong["manifest_sha256"] = "0" * 64
            with self.subTest(mutate=mutate), self.assertRaises(ValueError):
                pack.verify_graph(self.root, rows, pack.digest(manifest), wrong)

    def test_no_dev_composer_or_unlocked_node_dependencies(self):
        self.put("backend/composer.lock", pack.canonical_json({"packages": [{"name": "a/b", "version": "1.0"}]}))
        installed = {"dev": False, "dev-package-names": [], "packages": [{"name": "a/b", "version": "1.0"}]}
        self.put("backend/vendor/composer/installed.json", pack.canonical_json(installed))
        self.put("bot/package-lock.json", pack.canonical_json({"packages": {"node_modules/tool": {"version": "1", "integrity": "sha512-test"}}}))
        node = {"packages": {"node_modules/tool": {"version": "1", "integrity": "sha512-test"}}}
        self.put("bot/node_modules/.package-lock.json", pack.canonical_json(node))
        pack.production_dependencies(self.root)
        for change in ["dev", "version", "node_dev", "node_integrity"]:
            bad, bad_node = copy.deepcopy(installed), copy.deepcopy(node)
            if change == "dev":
                bad["dev"] = True
            elif change == "version":
                bad["packages"][0]["version"] = "2"
            elif change == "node_dev":
                bad_node["packages"]["node_modules/tool"]["dev"] = True
            else:
                bad_node["packages"]["node_modules/tool"]["integrity"] = "wrong"
            self.put("backend/vendor/composer/installed.json", pack.canonical_json(bad))
            self.put("bot/node_modules/.package-lock.json", pack.canonical_json(bad_node))
            with self.subTest(change=change), self.assertRaises(ValueError):
                pack.production_dependencies(self.root)

    def test_tracked_runtime_is_selected_and_untracked_source_not_shipped(self):
        self.put("backend/app/a.php")
        self.put("backend/tests/private.php")
        subprocess.run(["git", "init", "-q"], cwd=self.root, check=True)
        subprocess.run(["git", "add", "."], cwd=self.root, check=True)
        subprocess.run(["git", "-c", "user.name=Artifact Test", "-c", "user.email=artifact@example.invalid",
                        "commit", "-qm", "fixture"], cwd=self.root, check=True)
        self.put("backend/app/untracked.php", b"must not ship")
        policy = copy.deepcopy(POLICY)
        policy["required_files"] = []
        policy["generated_roots"] = []
        rows = pack.select(self.root, policy, "HEAD")
        self.assertEqual(set(rows), {"backend/app/a.php"})
        self.put("backend/app/a.php", b"changed")
        with self.assertRaises(ValueError):
            pack.select(self.root, policy, "HEAD")

    def test_cli_refuses_non_native_host_before_reading_private_runtime(self):
        with patch.object(pack.platform, "system", return_value="Windows"):
            with self.assertRaisesRegex(ValueError, "native Linux ARM64"):
                pack.package(self.root, self.root / "output", "a" * 40, "release-20261203.1", "b" * 64, "1-1")

    def test_release_smoke_gate_and_relative_requires_are_packaged(self):
        repository = Path(__file__).resolve().parents[2]
        gate = "bot/scripts/release-preflight.js"
        self.assertIn(gate, POLICY["source_files"])
        self.assertIn(gate, POLICY["required_files"])
        policy = copy.deepcopy(POLICY)
        policy["generated_roots"] = []
        policy["required_files"] = [gate]
        selected = pack.select(repository, policy, "HEAD")
        pending, closure = [gate], set()
        while pending:
            name = pending.pop()
            if name in closure:
                continue
            self.assertIn(name, selected)
            closure.add(name)
            contents = (repository / name).read_text(encoding="utf-8")
            for dependency in re.findall(r'require\(["\'](\.[^"\']+)["\']\)', contents):
                target = posixpath.normpath(posixpath.join(posixpath.dirname(name), dependency))
                candidates = [target, target + ".js", target + ".json", target + "/index.js"]
                matches = [candidate for candidate in candidates if candidate in selected]
                self.assertTrue(matches, "Unpackaged release gate dependency: " + target)
                pending.append(matches[0])
        self.assertEqual(closure, {gate, "bot/services/botApiClient.js", "bot/config/runtime.js"})
        package = json.loads((repository / "bot/package.json").read_text(encoding="utf-8"))
        for dependency in ["redis", "dotenv"]:
            self.assertIn(dependency, package["dependencies"])
        rows = pack.inventory(repository, {name: selected[name] for name in closure}, policy)
        archive_path = self.root / "release-gate.tar.gz"
        pack.write_archive(repository, rows, archive_path, 123)
        with tarfile.open(archive_path) as archive:
            self.assertEqual(set(archive.getnames()), closure)
            self.assertEqual(archive.extractfile(gate).read(), (repository / gate).read_bytes())
        policy["source_files"].remove(gate)
        with self.assertRaisesRegex(ValueError, "Required runtime file absent"):
            pack.select(repository, policy, "HEAD")

    def test_dependency_docs_omission_is_exact_hash_and_never_executable_code(self):
        body = b"public placeholder documentation"
        path = self.put("bot/node_modules/example/README.md", body)
        policy = copy.deepcopy(POLICY)
        policy["excluded_dependency_files"] = [{"path": "bot/node_modules/example/README.md",
                                                "sha256": pack.digest(body)}]
        self.assertTrue(pack.excluded_dependency_file("bot/node_modules/example/README.md", path, policy))
        path.write_bytes(b"changed")
        with self.assertRaises(ValueError):
            pack.excluded_dependency_file("bot/node_modules/example/README.md", path, policy)
        code = self.put("bot/node_modules/example/index.js", body)
        policy["excluded_dependency_files"] = [{"path": "bot/node_modules/example/index.js",
                                                "sha256": pack.digest(body)}]
        with self.assertRaises(ValueError):
            pack.excluded_dependency_file("bot/node_modules/example/index.js", code, policy)

    def test_end_to_end_synthetic_release_receipts_match_archive_and_graph(self):
        output = self.root / "candidate"
        self.root = self.root / "source"
        self.root.mkdir()
        for name in ["backend/artisan", "backend/bootstrap/app.php", "backend/bootstrap/providers.php",
                     "backend/public/index.php", "backend/composer.json", "backend/package-lock.json",
                     "backend/vendor/autoload.php", "bot/index.js", "bot/package.json",
                     "bot/node_modules/grammy/package.json", "bot/scripts/release-preflight.js"]:
            self.put(name, b"{}")
        self.put("deploy/artifact/runtime-policy.json", pack.canonical_json(POLICY))
        checker = Path(__file__).resolve().parents[2] / "scripts/check-build-graph.cjs"
        self.put("scripts/check-build-graph.cjs", checker.read_bytes())
        self.put(".gitignore", b"backend/vendor/\nbot/node_modules/\nbackend/public/build/\n")
        self.put("backend/composer.lock", pack.canonical_json({"packages": []}))
        self.put("backend/vendor/composer/installed.json",
                 pack.canonical_json({"dev": False, "dev-package-names": [], "packages": []}))
        packages = {"node_modules/grammy": {"version": "1.0", "integrity": "sha512-synthetic"}}
        self.put("bot/package-lock.json", pack.canonical_json({"packages": packages}))
        self.put("bot/node_modules/.package-lock.json", pack.canonical_json({"packages": packages}))
        manifest = b'{"a":{"file":"a.js"}}'
        self.put("backend/public/build/manifest.json", manifest)
        self.put("backend/public/build/a.js", b"console.log('synthetic');")
        subprocess.run(["git", "init", "-q"], cwd=self.root, check=True)
        subprocess.run(["git", "add", "."], cwd=self.root, check=True)
        subprocess.run(["git", "-c", "user.name=Artifact Test", "-c", "user.email=artifact@example.invalid",
                        "commit", "-qm", "synthetic release"], cwd=self.root, check=True)
        commit = pack.run(self.root, "git", "rev-parse", "HEAD")
        subprocess.run(["git", "tag", "release-20261203.1"], cwd=self.root, check=True)
        real_run = pack.run

        def commands(root, *args):
            # Only native host/tool labels are synthetic. Git, Node graph checking,
            # package validation, selection, inventory and archive I/O execute.
            if args[0] in {"php", "composer"} or args == ("node", "--version"):
                return "synthetic-tool-version"
            return real_run(root, *args)

        with patch.object(pack.platform, "system", return_value="Linux"), \
                patch.object(pack.platform, "machine", return_value="aarch64"), \
                patch.object(pack, "run", side_effect=commands):
            summary = pack.package(self.root, output, commit, "release-20261203.1", pack.digest(manifest), "123-1")
        receipt = json.loads((output / "receipt.json").read_text(encoding="utf-8"))
        self.assertFalse(summary["activation_authorized"])
        self.assertEqual(receipt["commit"], commit)
        self.assertEqual(receipt["archive"]["sha256"], pack.digest((output / "runtime.tar.gz").read_bytes()))
        self.assertEqual(receipt["build_graph_sha256"], pack.digest((output / "build-graph.json").read_bytes()))
        self.assertEqual(set(p.name for p in output.iterdir()),
                         {"runtime.tar.gz", "receipt.json", "build-graph.json", "SHA256SUMS"})
        with tarfile.open(output / "runtime.tar.gz") as archive:
            self.assertEqual(set(archive.getnames()), set(receipt["files"]))
            for entry in archive:
                self.assertEqual(pack.digest(archive.extractfile(entry).read()), receipt["files"][entry.name]["sha256"])
        for line in (output / "SHA256SUMS").read_text(encoding="ascii").splitlines():
            sha, name = line.split("  ")
            self.assertEqual(sha, pack.digest((output / name).read_bytes()))


if __name__ == "__main__":
    unittest.main()
