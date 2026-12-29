#!/usr/bin/env python3
"""The checks of the two release workflows. It reads only; the workflows write.

  release-guard.py stamp   --version X.Y.Z --ref REF --sha SHA --runs FILE
  release-guard.py race    --version X.Y.Z --sha SHA
  release-guard.py resolve --tag vX.Y.Z
  release-guard.py notes   --tag vX.Y.Z

`stamp` runs before Stamp Release changes anything. It wants a run on `main`, a
version above every released one, notes under `[Unreleased]`, and a green Tests
run for exactly SHA. FILE is the answer of the GitHub API for the runs of
tests.yml (`workflow_runs`). It also does the checks of `race`.

`race` asks the remote again right before the push: `main` is still at SHA, and
the version is above every release there.

`resolve` checks a tag that exists: its form, its commit on `main`, its notes.
It prints `tag=` and `prev_tag=` for $GITHUB_OUTPUT. The previous
tag is the highest version below this one in the history of this one, so new
notes for an old release do not start at a newer tag. It is empty for the first
release: the notes then have no list of pull requests and no compare link.

`notes` prints the section of the version from the CHANGELOG.md of the tag.

--repo names the git checkout; the default is the one that holds this script.
Exit codes: 0 clean, 1 a failed check.
"""

from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
from pathlib import Path

Version = tuple[int, int, int]

NUMBER = r"(0|[1-9][0-9]*)"
SEMVER = re.compile(rf"{NUMBER}\.{NUMBER}\.{NUMBER}")
REF_LINE = re.compile(r"\[[^\]]+\]:\s+\S+\s*")


class Failure(Exception):
    pass


def git(repo: Path, *args: str) -> str:
    result = subprocess.run(["git", "-C", str(repo), *args], capture_output=True, text=True)
    if result.returncode != 0:
        raise Failure(f"git {args[0]} failed: {result.stderr.strip()}")
    return result.stdout


def parse(version: str) -> Version | None:
    match = SEMVER.fullmatch(version)
    return (int(match[1]), int(match[2]), int(match[3])) if match else None


def released(repo: Path, *filters: str) -> dict[Version, str]:
    """The vX.Y.Z tags; a tag of another form is not a release."""
    return releases(git(repo, "tag", "--list", "v*", *filters).split("\n"))


def releases(tags: list[str]) -> dict[Version, str]:
    return {version: tag for tag in tags if tag.startswith("v") and (version := parse(tag[1:])) is not None}


def section(text: str, heading: str) -> str:
    """The text under `## [heading]`, without the link references at the end."""
    lines: list[str] = []
    found = False
    for line in text.split("\n"):
        if line.startswith("## ["):
            if found:
                break
            found = line.startswith(f"## [{heading}]")
        elif found and not REF_LINE.fullmatch(line):
            lines.append(line)
    if not found:
        raise Failure(f"CHANGELOG.md has no `## [{heading}]` section.")
    # Subheadings alone say nothing about the release.
    if not any(line.strip() and not line.startswith("#") for line in lines):
        raise Failure(f"the `## [{heading}]` section of CHANGELOG.md is empty.")
    return "\n".join(lines).strip("\n")


def check_ci(runs_file: str, sha: str) -> None:
    try:
        data = json.loads(Path(runs_file).read_text(encoding="utf-8"))
        runs = [
            run
            for run in data["workflow_runs"]
            if run["head_sha"] == sha and run["head_branch"] == "main" and run["event"] in ("push", "workflow_dispatch")
        ]
        newest = max(runs, key=lambda run: run["run_number"], default=None)
        state = newest and (newest["conclusion"] or newest["status"])
    except (OSError, ValueError, KeyError, TypeError) as error:
        raise Failure(f"cannot read the Tests runs: {error!r}")
    if state is None:
        raise Failure(f"no Tests run on main for {sha}. If none starts, run the Tests workflow on main by hand. Then stamp again.")
    if state != "success":
        raise Failure(f"the Tests run of {sha} is not green but `{state}`. Wait for it or repair main, then stamp again.")


def check_race(repo: Path, version: Version, sha: str) -> None:
    remote = {}
    # The tags come from the remote: one may be newer than this checkout.
    for line in filter(None, git(repo, "ls-remote", "origin", "refs/heads/main", "refs/tags/v*").split("\n")):
        target, name = line.split("\t")
        remote[name] = target
    tags = releases([name.removeprefix("refs/tags/") for name in remote])
    if version in tags:
        raise Failure(f"tag {tags[version]} already exists.")
    if tags and version < max(tags):
        raise Failure(f"{'.'.join(map(str, version))} is not above the newest release {tags[max(tags)]}.")
    main = remote.get("refs/heads/main")
    if main != sha:
        raise Failure(f"main moved: this run is for {sha}, main is at {main}. Nothing was pushed; stamp again.")


def stamp(repo: Path, args: argparse.Namespace) -> None:
    version = version_of(args.version)
    if args.ref != "refs/heads/main":
        raise Failure(f"Stamp Release runs on main only, not on {args.ref}.")
    head = git(repo, "rev-parse", "HEAD").strip()
    if head != args.sha:
        raise Failure(f"the checkout is at {head}, not at {args.sha}.")
    check_race(repo, version, args.sha)
    section((repo / "CHANGELOG.md").read_text(encoding="utf-8"), "Unreleased")
    check_ci(args.runs, args.sha)
    print(f"{args.version} can be stamped on {args.sha}.")


def version_of(text: str) -> Version:
    version = parse(text)
    if version is None:
        raise Failure(f"the version must be X.Y.Z, got: {text}")
    return version


def tag_of(repo: Path, tag: str) -> Version:
    version = parse(tag[1:]) if tag.startswith("v") else None
    if version is None:
        raise Failure(f"the tag must be vX.Y.Z, got: {tag}")
    if version not in released(repo):
        raise Failure(f"tag {tag} does not exist.")
    return version


def tag_notes(repo: Path, tag: str) -> str:
    return section(git(repo, "show", f"refs/tags/{tag}:CHANGELOG.md"), tag[1:])


def resolve(repo: Path, tag: str) -> None:
    version = tag_of(repo, tag)
    # A shallow history has no ancestors, so every answer below would be wrong.
    if git(repo, "rev-parse", "--is-shallow-repository").strip() == "true":
        raise Failure("the checkout is shallow. In CI check out with fetch-depth: 0.")
    if tag not in released(repo, "--merged", "refs/remotes/origin/main").values():
        raise Failure(f"the commit of {tag} is not on main.")
    tag_notes(repo, tag)
    below = {v: t for v, t in released(repo, "--merged", f"refs/tags/{tag}").items() if v < version}
    print(f"tag={tag}\nprev_tag={below[max(below)] if below else ''}")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--repo", type=Path, default=Path(__file__).resolve().parent.parent)
    commands = parser.add_subparsers(dest="command", required=True)
    for name, options in {
        "stamp": ("version", "ref", "sha", "runs"),
        "race": ("version", "sha"),
        "resolve": ("tag",),
        "notes": ("tag",),
    }.items():
        command = commands.add_parser(name)
        for option in options:
            command.add_argument(f"--{option}", required=True)
    args = parser.parse_args()

    try:
        if args.command == "stamp":
            stamp(args.repo, args)
        elif args.command == "race":
            check_race(args.repo, version_of(args.version), args.sha)
        elif args.command == "resolve":
            resolve(args.repo, args.tag)
        else:
            tag_of(args.repo, args.tag)
            print(tag_notes(args.repo, args.tag))
    except (Failure, OSError) as error:
        # The form that GitHub shows on the page of the run.
        print(f"::error::{error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
