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

`sync` stops before it writes anything when a file of the copy was edited, when
provenance.json lists local changes, when the version would go down, or when the
contract changed under the same version. The same commit gives the same bytes. A
copy whose files are current stays as it is, with the commit it names.

--repo names the git checkout; the default is the one that holds this script.
Exit codes: 0 clean, 1 a failed check.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import subprocess
import sys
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
    result = subprocess.run(["git", "-C", str(repo), *args], capture_output=True)
    if result.returncode != 0:
        raise Failure(f"git {args[0]} failed: {result.stderr.decode(errors='replace').strip()}")
    return result.stdout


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

        manifest = git(repo, "show", f"{self.commit}:{FOLDER}/{MANIFEST}")
        data = json_object(manifest, MANIFEST)
        self.version = version_of(data.get("version"), MANIFEST)

        # The list is the whitelist. A name with a folder in it could write
        # outside the copy, and a name of ours would replace what we record.
        names = data.get("files")
        if not isinstance(names, list) or not names:
            raise Failure(f"{MANIFEST} lists no files")
        for name in names:
            if not isinstance(name, str) or not PLAIN_NAME.fullmatch(name) or name in (MANIFEST, PROVENANCE, LICENSE):
                raise Failure(f"{MANIFEST} lists a file that cannot be copied: {name!r}")

        self.files = {name: git(repo, "show", f"{self.commit}:{FOLDER}/{name}") for name in names}
        self.files[MANIFEST] = manifest
        self.licence = git(repo, "show", f"{self.commit}:{LICENSE}")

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


def check(repo: Path, folder: Path) -> str:
    copy = Copy(folder)
    if not copy.recorded:
        raise Failure(f"{folder} has no {PROVENANCE}")
    source = Contract(repo, copy.commit)
    problems = [f"{name} is not the recorded file" for name in copy.edited()]
    if copy.hashes != source.hashes() or copy.version != source.version:
        problems.append(f"{PROVENANCE} does not match commit {copy.commit}")
    if read(folder / LICENSE) != source.licence:
        problems.append(f"{LICENSE} is not the one of the source")
    if problems:
        raise Failure("; ".join(problems))

    latest = Contract(repo, MAIN)
    if latest.hashes() == copy.hashes:
        return f"version {copy.version} is current"
    return f"version {copy.version} is a clean copy; version {latest.version} is available"


def sync(repo: Path, folder: Path, ref: str) -> str:
    source = Contract(repo, ref)
    copy = Copy(folder)
    licence = read(folder / LICENSE)

    if copy.recorded:
        if copy.local_changes:
            raise Failure(f"{PROVENANCE} lists local changes; bring them to the source or drop them first")
        if edited := copy.edited():
            raise Failure(f"edited or missing in the copy: {', '.join(edited)}; nothing was written")
        if number(source.version) < number(copy.version):
            raise Failure(f"the copy has version {copy.version}, commit {source.commit} has {source.version}")
        if source.version == copy.version and source.hashes() != copy.hashes:
            raise Failure(f"the contract changed but its version is still {source.version}; raise it in {MANIFEST}")

    # A file that nobody recorded belongs to the receiver.
    foreign = [name for name in source.files if name not in copy.hashes and read(folder / name) is not None]
    if licence is not None and licence != source.licence:
        if not copy.recorded or licence != Contract(repo, copy.commit).licence:
            foreign.append(LICENSE)
    if foreign:
        raise Failure(f"already there and not from the source: {', '.join(foreign)}; nothing was written")

    if copy.hashes == source.hashes() and licence == source.licence:
        return f"version {copy.version} is current, nothing to do"

    for name in copy.hashes.keys() - source.files.keys():
        (folder / name).unlink()
    for name, content in source.files.items():
        (folder / name).write_bytes(content)
    (folder / LICENSE).write_bytes(source.licence)
    # Last: a run that breaks off leaves files that differ from the old record.
    (folder / PROVENANCE).write_bytes(source.provenance())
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
    except Failure as failure:
        print(f"ui-contract: {failure}", file=sys.stderr)
        return 1
    print(f"ui-contract: {done}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
