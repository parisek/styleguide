#!/usr/bin/env python3
"""Copy the tools UI contract into a project that vendors it, or check a copy.

  ui-contract.py check --to DIR
  ui-contract.py sync  --to DIR [--ref REF]

DIR is the folder of the copy, for example ../test-kit/frontend/ui-contract.
Both commands read the contract from a commit of this checkout, never from the
working tree and never from the network. The commit must be on origin/main,
because only a reviewed contract leaves this repository. REF is origin/main when
it is not given.

The copy holds contract.json, the files that contract.json lists, the LICENSE of
this repository, and provenance.json: the source commit, the version and the
hash of each file.

`check` writes nothing. It fails when a file of the copy is not the one of the
recorded commit. An older version is allowed: it only says so.

`sync` stops before it writes anything when a file of the copy or its record is
not the one of the recorded commit, when provenance.json lists local changes, when the version would go down, or when the
contract changed under the same version. The same commit gives the same bytes. A
copy whose files are current stays as it is, with the commit it names.

--repo names the git checkout; the default is the one that holds this script.
Exit codes: 0 clean, 1 a failed check.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import Any

SOURCE = "https://github.com/parisek/styleguide"
FOLDER = "frontend/ui-contract"
MAIN = "refs/remotes/origin/main"
MANIFEST = "contract.json"
PROVENANCE = "provenance.json"
LICENSE = "LICENSE"

PLAIN_NAME = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]*")
SEMVER = re.compile(r"(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)")
COMMIT = re.compile(r"[0-9a-f]{40}")


class Failure(Exception):
    pass


def git(repo: Path, *args: str) -> bytes:
    # A partial clone would fetch a missing file by itself.
    env = os.environ | {"GIT_NO_LAZY_FETCH": "1"}
    result = subprocess.run(["git", "-C", str(repo), *args], capture_output=True, env=env)
    if result.returncode != 0:
        raise Failure(f"git {args[0]} failed: {result.stderr.decode(errors='replace').strip()}")
    return result.stdout


def regular_file(repo: Path, commit: str, path: str) -> bytes:
    """The bytes of a file; `git show` also answers for a folder and for a link."""
    entry = git(repo, "ls-tree", commit, "--", path).decode()
    if not entry.startswith(("100644 ", "100755 ")):
        raise Failure(f"{path} is not a regular file in {commit}")
    return git(repo, "show", f"{commit}:{path}")


def digest(content: bytes) -> str:
    return hashlib.sha256(content).hexdigest()


def number(version: str) -> tuple[int, ...]:
    return tuple(int(part) for part in version.split("."))


def json_object(content: bytes, name: str) -> dict[str, Any]:
    try:
        data = json.loads(content)
    except ValueError as error:
        raise Failure(f"{name} is not valid JSON: {error}") from error
    if not isinstance(data, dict):
        raise Failure(f"{name} is not a JSON object")
    return data


def version_of(value: object, name: str) -> str:
    if not isinstance(value, str) or not SEMVER.fullmatch(value):
        raise Failure(f"{name} has no version X.Y.Z")
    return value


class Contract:
    """The contract as one commit of the source holds it."""

    def __init__(self, repo: Path, ref: str) -> None:
        self.commit = git(repo, "rev-parse", "--verify", "--end-of-options", f"{ref}^{{commit}}").decode().strip()
        on_main = subprocess.run(
            ["git", "-C", str(repo), "merge-base", "--is-ancestor", self.commit, MAIN], capture_output=True
        )
        if on_main.returncode != 0:
            raise Failure(f"commit {self.commit} is not on origin/main of this checkout; fetch first, or merge it")

        manifest = regular_file(repo, self.commit, f"{FOLDER}/{MANIFEST}")
        data = json_object(manifest, MANIFEST)
        self.version = version_of(data.get("version"), MANIFEST)

        # The list is the whitelist. A name with a folder in it could write
        # outside the copy, and a name of ours would replace what we record.
        names = data.get("files")
        if not isinstance(names, list) or not names:
            raise Failure(f"{MANIFEST} lists no files")
        # On some disks a.css and A.css are one file.
        taken = {name.casefold() for name in (MANIFEST, PROVENANCE, LICENSE)}
        for name in names:
            if not isinstance(name, str) or not PLAIN_NAME.fullmatch(name) or name.casefold() in taken:
                raise Failure(f"{MANIFEST} lists a file that cannot be copied: {name!r}")
            taken.add(name.casefold())

        self.files = {name: regular_file(repo, self.commit, f"{FOLDER}/{name}") for name in names}
        self.files[MANIFEST] = manifest
        self.licence = regular_file(repo, self.commit, LICENSE)

    def hashes(self) -> dict[str, str]:
        return {name: digest(content) for name, content in self.files.items()}

    def provenance(self) -> bytes:
        record = {
            "repository": SOURCE,
            "commit": self.commit,
            "contractVersion": self.version,
            "sha256": self.hashes(),
            "localChanges": [],
        }
        return (json.dumps(record, indent=2) + "\n").encode()


def read(path: Path) -> bytes | None:
    # A write through a link would change a file outside the copy.
    if path.is_symlink() or (path.exists() and not path.is_file()):
        raise Failure(f"{path} is not a regular file")
    return path.read_bytes() if path.exists() else None


class Copy:
    """The copy in a receiver, with what it says about its source."""

    def __init__(self, folder: Path) -> None:
        self.folder = folder
        if folder.is_symlink() or not folder.is_dir():
            raise Failure(f"{folder} is not a folder; create it first")
        content = read(folder / PROVENANCE)
        self.recorded = content is not None
        self.commit = self.version = ""
        self.hashes: dict[str, str] = {}
        self.local_changes: list[Any] = []
        if content is None:
            return

        data = json_object(content, PROVENANCE)
        self.version = version_of(data.get("contractVersion"), PROVENANCE)
        commit, hashes, changes = data.get("commit"), data.get("sha256"), data.get("localChanges", [])
        if data.get("repository") != SOURCE:
            raise Failure(f"{PROVENANCE} names another source than {SOURCE}")
        if not isinstance(commit, str) or not COMMIT.fullmatch(commit):
            raise Failure(f"{PROVENANCE} has no full commit")
        if not isinstance(hashes, dict) or not all(
            PLAIN_NAME.fullmatch(name) and name not in (PROVENANCE, LICENSE) and isinstance(value, str)
            for name, value in hashes.items()
        ):
            raise Failure(f"{PROVENANCE} has no list of hashes")
        if not isinstance(changes, list):
            raise Failure(f"{PROVENANCE} has a localChanges that is not a list")
        self.commit, self.hashes, self.local_changes = commit, hashes, changes

    def edited(self) -> list[str]:
        """Files that are not what provenance.json records, missing ones included."""
        contents = {name: read(self.folder / name) for name in self.hashes}
        return [name for name, content in contents.items() if content is None or digest(content) != self.hashes[name]]

    def problems(self, source: Contract) -> list[str]:
        """What differs from SOURCE, the contract of the recorded commit.

        The record alone proves nothing: whoever edits a file can edit its hash.
        """
        problems = [f"{name} is not the recorded file" for name in self.edited()]
        if self.hashes != source.hashes() or self.version != source.version:
            problems.append(f"{PROVENANCE} does not match commit {self.commit}")
        return problems


def write(folder: Path, files: dict[str, bytes], old: set[str]) -> None:
    """Replace FILES in their order and remove OLD, or change nothing when FILES cannot be written.

    A new file takes the place of the old one, so another name of the old file
    (a hard link) keeps its content.
    """
    with tempfile.TemporaryDirectory(prefix=".ui-contract-", dir=folder) as staging:
        for name, content in files.items():
            (Path(staging) / name).write_bytes(content)
        for name in files:
            os.replace(Path(staging) / name, folder / name)
    for name in old:
        (folder / name).unlink()


def check(repo: Path, folder: Path) -> str:
    copy = Copy(folder)
    if not copy.recorded:
        raise Failure(f"{folder} has no {PROVENANCE}")
    source = Contract(repo, copy.commit)
    problems = copy.problems(source)
    if read(folder / LICENSE) != source.licence:
        problems.append(f"{LICENSE} is not the one of the source")
    if problems:
        raise Failure("; ".join(problems))

    latest = Contract(repo, MAIN)
    if latest.hashes() == copy.hashes:
        if latest.licence != source.licence:
            return f"version {copy.version} is a clean copy; the source has another {LICENSE}"
        return f"version {copy.version} is current"
    if latest.version == copy.version:
        return f"version {copy.version} is a clean copy; the source changed without a new version"
    return f"version {copy.version} is a clean copy; version {latest.version} is available"


def sync(repo: Path, folder: Path, ref: str) -> str:
    source = Contract(repo, ref)
    copy = Copy(folder)
    licence = read(folder / LICENSE)

    if copy.recorded:
        if copy.local_changes:
            raise Failure(f"{PROVENANCE} lists local changes; bring them to the source or drop them first")
        recorded = Contract(repo, copy.commit)
        if problems := copy.problems(recorded):
            raise Failure(f"{'; '.join(problems)}; nothing was written")
        if number(source.version) < number(copy.version):
            raise Failure(f"the copy has version {copy.version}, commit {source.commit} has {source.version}")
        if source.version == copy.version and source.hashes() != copy.hashes:
            raise Failure(f"the contract changed but its version is still {source.version}; raise it in {MANIFEST}")

    # A file that nobody recorded belongs to the receiver. Without a record, one
    # with the same bytes is what a first run left that broke off.
    foreign = [
        name
        for name, content in source.files.items()
        if name not in copy.hashes and read(folder / name) not in (None, content)
    ]
    if licence is not None and licence != source.licence:
        if not copy.recorded or licence != recorded.licence:
            foreign.append(LICENSE)
    if foreign:
        raise Failure(f"already there and not from the source: {', '.join(foreign)}; nothing was written")

    if copy.hashes == source.hashes() and licence == source.licence:
        return f"version {copy.version} is current, nothing to do"

    write(
        folder,
        source.files | {LICENSE: source.licence, PROVENANCE: source.provenance()},
        copy.hashes.keys() - source.files.keys(),
    )
    return f"version {copy.version or 'none'} -> {source.version}, commit {source.commit}"


def main() -> int:
    parser = argparse.ArgumentParser(description="Copy the tools UI contract into a project, or check a copy.")
    parser.add_argument("--repo", type=Path, default=Path(__file__).resolve().parent.parent)
    commands = parser.add_subparsers(dest="command", required=True)
    for name in ("check", "sync"):
        command = commands.add_parser(name)
        command.add_argument("--to", type=Path, required=True, metavar="DIR")
        if name == "sync":
            command.add_argument("--ref", default=MAIN)
    args = parser.parse_args()

    try:
        done = check(args.repo, args.to) if args.command == "check" else sync(args.repo, args.to, args.ref)
    except (Failure, OSError) as failure:
        print(f"ui-contract: {failure}", file=sys.stderr)
        return 1
    print(f"ui-contract: {done}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
