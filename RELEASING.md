# Release flow for parisek/styleguide

Same shape as `parisek/definition-kit`, `parisek/acf-json-schema` and
`parisek/timber-kit` — the process is deliberately identical across the packages
so nobody has to remember which repo they are in. Only step 1 differs, because
only the pre-release verification is package-specific.

## Prerequisites

- Push access to the `parisek/styleguide` GitHub repository
- Packagist maintainer role (first release only — thereafter the webhook auto-updates)
- Node for the `dist/` check in step 1

## Steps

### 1. Verify locally

```bash
composer check                       # PHPUnit + PHPStan + ADR index
cd frontend && npm ci && npm run build && cd ..
git diff --exit-code -- dist/        # committed dist/ must rebuild identically
```

`composer check` must be green and the `dist/` diff must be empty. The SPA bundle
is committed, so a release carrying a stale `dist/` ships a frontend that does
not match its own source — CI enforces this on every PR (`dist/ is reproducible
from frontend/`), and it is worth re-running before a tag because the failure
mode is silent for consumers.

Optionally verify a consumer against the *published* version rather than the
symlinked dev copy (`composer styleguide:remote` in the consumer, then
`composer update parisek/styleguide`) — see AGENTS.md § Local development.

Then run the release security review (`docs/process.md`, section 6) on the
range from the newest tag to the `main` commit that the workflow will stamp.
Stamp Release adds only the changelog stamp, so that commit is the reviewed one.
Post the `<!-- agent:security-review -->` record on the milestone's `[Roadmap]`
issue. A Critical or High finding blocks the release until its fix merges and
the review runs again. Section 6 also sets the full audit once per minor
version and the issue for each Medium or Low finding.

### 2. Make sure changes sit under `[Unreleased]`

Behaviour-affecting changes belong under `## [Unreleased]` in `CHANGELOG.md`
(Keep a Changelog: `### Added`, `### Changed`, `### Fixed`, `### Removed`) —
normally added by their own PR. **Don't hand-stamp a version heading** — the
workflow does that, and hand-stamping skips the guards in step 3.

### 3. Trigger the Stamp Release workflow

Actions tab → **Stamp Release** → Run workflow → enter `X.Y.Z` (no `v` prefix).

It runs on `main` only, one run at a time. Before it changes anything,
`scripts/release-guard.py` wants:

- a version `X.Y.Z` above every released one,
- notes under `[Unreleased]`,
- a green `Tests` run on `main` for exactly this commit, with all its jobs. While
  that run is still going, Stamp Release fails; wait and start it again. The job
  repeats no test and installs nothing, because it holds a token that can write
  to `main`.

The merge of a Dependabot pull request can start no `Tests` run. Then, or when the
last run is old, start one: Actions tab → **Tests** → Run workflow on `main`.

Then it stamps `[Unreleased]` → `[X.Y.Z] - DATE`, commits `Release X.Y.Z`, tags
`vX.Y.Z`, pushes, and dispatches `release.yml` — which builds the GitHub Release
from the tag's CHANGELOG section. The green run belongs to the parent of the release
commit, which changes only `CHANGELOG.md`.

The workflow also writes the compare links at the bottom of `CHANGELOG.md`
(`scripts/changelog-links.py sync`): `[Unreleased]` moves to the new tag, and
`[X.Y.Z]` gets the range from the newest earlier tag. It fails if the reference
block is missing. If `main` moved in the meantime, nothing is pushed: use
Run workflow again, because Re-run jobs keeps the old commit. Do not edit the links by hand. The `Tests` workflow and
`composer check` run `scripts/changelog-links.py check` and fail on drift; run
`python3 scripts/changelog-links.py sync` to repair it.

### 4. Packagist

Packagist auto-updates via the GitHub webhook. Verify the new version appears at
`https://packagist.org/packages/parisek/styleguide` within a few minutes.

### 5. Consumers

`composer update parisek/styleguide` in each project. Constraints are `^1.x`, so
a minor lands without a constraint bump — except where a consumer pins a floor
against a feature (e.g. `parisek/definition-kit` requires `^1.7` for
`ComponentParser::KIND_VALUES`).

## Why not tag by hand

`git tag vX.Y.Z && git push origin vX.Y.Z` works — `release.yml` triggers on the
tag — and this repo's AGENTS.md documented exactly that until 2026-07, from
before `release-stamp.yml` existed. It skips the guards
of step 3, above all the green `Tests` run of the stamped commit. `release.yml`
refuses a tag that is not `vX.Y.Z`, whose commit is not on `main`, or that has no
notes in its own `CHANGELOG.md`, but by then the tag is public. Prefer step 3.

## Regenerate a release

Actions tab → **Release** → Run workflow → a tag that is on `main` and has notes
in its own `CHANGELOG.md`. The notes come from
the `CHANGELOG.md` of that tag. The list of pull requests and the compare link
start at the highest lower version in the history of the tag, also when newer
releases exist. The first release has neither.
