---
name: release
description: Publish a new version of the SDK, or troubleshoot the automated patch release. Use when asked to release or tag, or when the release, tag or weekly update workflow declines or fails.
---
# Release

A `vX.Y.Z` tag publishes: `release.yml` creates the GitHub release from `CHANGELOG.md`. Ask the maintainer to confirm the version number before tagging. Patch releases for dependency updates are automatic (`docs/automation.md`).

## Manual release

1. Choose the version (semantic versioning): fixes only is a patch, compatible new behaviour a minor, anything that can break a caller a major.
2. On a branch such as `chore/release-X.Y.Z` (leave `composer.lock` out if you can):
   - Set `Version::VERSION` in `src/Version.php`.
   - In `CHANGELOG.md`, move everything under `## [Unreleased]` into `## [X.Y.Z] - YYYY-MM-DD`, leave `## [Unreleased]` empty, and update the compare links at the bottom.
3. Check it:

   ```bash
   RELEASE_TAG=vX.Y.Z php tools/check-release.php
   composer check
   ```

4. Merge through a pull request. Wait for CI on `main` to pass: `release.yml` does not run it.
5. Tag the merged commit and push only that tag:

   ```bash
   git fetch origin
   git tag -a vX.Y.Z <merged-commit-sha> -m vX.Y.Z
   git push origin vX.Y.Z
   ```

6. Confirm the run: `gh run list --workflow release.yml`.

Never move, delete or reuse a published tag. Publish a new patch instead.

## When the automation declines or fails

| Symptom | Cause and action |
|---|---|
| Weekly run fails at "Check setup" | App variable or secret missing. See `docs/automation.md`. |
| Warning "No version bump" | Unreleased changes. Release manually when ready. |
| Pull request does not merge | Approval or a required check missing, or `main` moved ahead. |
| "Version.php changed with composer.lock outside the automated pull request" | Expected for a manual release that also changes the lock: do steps 3, 5 and 6. Otherwise find out who changed the version before tagging. |
| "Not exactly one commit by the release bot" | Someone added or rewrote a commit on the weekly pull request. Review the merged change, then release manually. |
| "Automated release declined" | The merged commit is not a clean patch release. The log gives the reason. Release manually. |
| Prepared version merged but not tagged, only because the run failed (setup, network) | Fix the cause and re-run the `Automated Release Tag` run. |
| Prepared version merged but the run declined | Do not tag it as it is: the generated changelog says the code is unchanged. Do all the manual steps, rewriting that section to describe everything since the last tag. |
| Release workflow says the commit is not on `main` | The tag points at the wrong commit. Tell the maintainer. |

To reproduce the tag decision locally, with `main` and tags up to date:

```bash
php tools/release-automation.php verify-merge <commit-sha>
```

It prints the tag, or nothing when there is nothing to tag, and exits 3 when it declines. `prepare` is for the workflow: it rewrites `src/Version.php` and `CHANGELOG.md`.
