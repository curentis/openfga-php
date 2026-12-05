# Dependency update and release automation

For maintainers of this repository. SDK users do not need this page.

## What runs

1. **Weekly Dependency Update** (`dependency-update.yml`, Mondays or by hand): resolves a new `composer.lock`, prepares the next patch version when that is safe, runs `composer check` on the result, then opens a pull request from `chore/auto-dependency-update` with auto-merge on.
2. The pull request merges once the branch rules are satisfied (see [Branch rules](#5-branch-rules-on-main)).
3. **Automated Release Tag** (`tag-release.yml`): checks the merged commit and creates the tag `vX.Y.Z` on it.
4. **Release** (`release.yml`, the only publisher): the tag starts it. It requires the commit to be on `main`, runs `tools/check-release.php` and publishes the GitHub release.

The release logic is in `tools/ReleaseAutomation.php`, tested by `composer test:unit`.

## When there is a version bump

The pull request contains `composer.lock`, the new `Version::VERSION` and a `CHANGELOG.md` section with its compare links.

No bump is prepared, and **the pull request still opens with `composer.lock` only**, when any of these is true:

- `src/`, `composer.json` (including `require-dev`), `LICENSE`, `NOTICE` or `.gitattributes` changed since the latest `vX.Y.Z` tag.
- `## [Unreleased]` in `CHANGELOG.md` has entries, or the changelog does not have the expected headings and compare link.
- `Version::VERSION` does not match the latest tag, or that tag is not an ancestor of `main`.
- There is no `vX.Y.Z` tag.

The lock file only affects development of this repository, so holding it back until the next release would only delay security fixes in the toolchain. The run shows a warning and the pull request body gives the reason. Merging a lock-only pull request releases nothing.

## What the tag workflow requires

All of these, otherwise no tag is created:

- The commit is the merge commit of a merged pull request authored by `curentis-release-bot[bot]`, from `chore/auto-dependency-update` in this repository, into `main`.
- That pull request has exactly one commit, with the bot as both author and committer.
- It changes only `composer.lock`, or exactly `composer.lock`, `src/Version.php` and `CHANGELOG.md`.
- `Version.php` differs only in the version, which is the next patch.
- `CHANGELOG.md` is exactly the generated section.
- None of the paths listed above changed between the latest tag and the commit before the merge, so work that landed while the pull request was open does not ship as a patch.
- `tools/check-release.php` passes.
- `Version::VERSION` in the commit, read again through the API by the job that creates the tag, equals the tag.

The tag always points at the verified commit, even if `main` has moved on. The verifier is run from the parent commit, so the merge being checked cannot change it.

The one-commit rule applies when there is a tag to create. Do not use **Update branch** or push fixes to the weekly pull request: that adds a commit, and the run fails instead of tagging. Run **Weekly Dependency Update** again to rebuild it.

The commit rule is only a second check, because commit author and committer can be forged by anyone able to push to the branch. [Restricting the update branch](#3-tag-rules) is the stronger control.

If `src/Version.php` and `composer.lock` change in a merge that is not recognised as the bot's pull request, the run fails and creates no tag.

## Security model

| Job | Runs package code | Has the App key | Can write |
|---|---|---|---|
| `resolve` | No (`--no-install --no-scripts --no-plugins`) | No | No |
| `verify` (both workflows) | Yes | No | No |
| `open-pr` | No | Yes | Contents and pull requests, through the App token |
| `tag` | No, and no repository code | Yes | Contents, through the App token |

Files pass between jobs with a SHA-256 manifest whose hash is an output of the job that ran no package code.

## One-time owner setup

Do these in order. Until they are done, the weekly run fails at "Open pull request" and nothing is merged or released.

### 1. The GitHub App

Add this repository to the existing release App installation (`curentis-release-bot`). It needs **Contents: read and write** and **Pull requests: read and write**, and nothing else.

The App is shared with other repositories, so a leaked private key affects all of them. Generate a separate key for this repository so that it can be revoked on its own.

### 2. The environment, restricted before it holds a key

1. In **Settings → Environments**, create `release-automation`, or open it if a workflow run already created it (GitHub creates it with no restrictions).
2. Set **Deployment branches** to `main` only. **Do this before adding the secret**, or a workflow on any branch could read the key.
3. Do not add required reviewers, or the runs will wait for a person.
4. Add the variable `RELEASE_APP_CLIENT_ID` (the App's client ID) and the secret `RELEASE_APP_PRIVATE_KEY`. Delete the downloaded key file afterwards.

### 3. Tag rules

Anyone who can push a `v*` tag can publish a version. `release.yml` does not run CI: for a tag pushed by hand it checks only that the commit is on `main` and that the version and changelog match. A tag push also runs the workflow file from the tagged commit, so those checks catch mistakes and do not stop someone who can create tags. Package registries such as Packagist read tags directly, whatever the workflow does.

Create two **tag rulesets** for `refs/tags/v*`:

| Ruleset | Rules | Bypass list |
|---|---|---|
| Tag creation | Restrict creations | The release App, and the owner (Repository admin role) |
| Tag immutability | Restrict updates, restrict deletions | Nobody |

Two rulesets are needed because a bypass actor bypasses every rule in its ruleset.

Also create a **branch ruleset** for `chore/auto-dependency-update` that restricts creations and updates, with only the release App on the bypass list. This is the control over what reaches that branch: the tag workflow's commit check relies on metadata that can be forged, and a workflow file changed on the branch takes effect when it merges. Do this before choosing option B below.

### 4. Auto-merge

In **Settings → General**, allow squash merging and enable **Allow auto-merge**. Without it the weekly run opens the pull request and then fails.

### 5. Branch rules on `main`

Today one ruleset requires one approval, code-owner review, approval of the last push, the `gate` check on an up-to-date branch, and squash merges. With that, auto-merge waits for a person.

**Option A: change nothing.** Approve the weekly pull request; auto-merge, tag and release then happen by themselves. This gives up no protection.

**Option B: split the ruleset** so that only the release App skips approval:

| Ruleset | Rules | Bypass list |
|---|---|---|
| A: always | Pull request required (0 approvals, squash only), required checks `gate` and `automation-guard` on an up-to-date branch, linear history, no force-push, no deletion | Nobody |
| B: approvals | 1 approval, code-owner review, approval of the last push, dismiss stale approvals | The release App only, "for pull requests only" |

- `automation-guard` comes from `.github/workflows/automation-guard.yml`, which arrives with pull request #33. Merge that first and add the check as required only after it has reported once, or every pull request will wait for it.
- **Not verified:** whether GitHub's native auto-merge honours a bypass in ruleset B. Test it with one run. If the pull request still waits for approval, nothing is unsafe; you are back to option A.
- What it gives up: no person has to look at a change the release App merges. Whoever obtains the App key, or gets code onto `main` that runs in `release-automation`, can merge and tag anything that passes the required checks. Those checks run from the pull request's own branch.
- Add other bot Apps to the bypass list only if their pull requests should also merge unreviewed.

Setting required approvals to 0 for everyone is not recommended: it removes the review requirement for every author, not only the bot.

### 6. CODEOWNERS

`.github/CODEOWNERS` names `@curentis/openfga-php-maintainers`. That team does not exist (`curentis` is a user account), so GitHub reports an unknown owner and **code-owner review is not enforced**. Replace it with real accounts that have write access, for example `@curentis` plus a second maintainer. Once it is valid, code-owner review applies, and nobody can approve their own pull request.

### 7. First run

Close any open Dependabot pull requests for Composer packages. Then run **Weekly Dependency Update** from the Actions tab and watch it through to the release.

## Behaviour to know about

- Applications that install this package ignore its `composer.lock`. An automated patch release has the same `src/` code (apart from `Version::VERSION`), `composer.json`, `LICENSE`, `NOTICE` and `.gitattributes` as the previous one. Its package differs in the version and the changelog, and in any change since that release to other shipped files, such as `README.md` or `SUPPORTED_RUNTIMES.md`.
- The changelog date is the day the pull request was prepared, not the day it was merged.
- Dependabot now updates GitHub Actions only. The weekly run updates within the constraints in `composer.json`, so a new major version of a dependency has to be added by hand.
- The lock stays on Guzzle 7 (`--with` in `dependency-update.yml`). CI tests Guzzle 8 in its own matrix cell.
- New package versions are taken as soon as they are published; there is no cooldown.
- A failing check means no pull request is opened or updated. Composer 2.9 and later also refuse to resolve versions with known security advisories; if no fixed version fits the constraints, the run fails until you act.
- If `main` moves while the pull request is open, it waits until the next run rebuilds the branch from `main`.
- Closing the bot's pull request does not reject an update: the next run proposes it again.
- Do not push to `chore/auto-dependency-update`. The workflow overwrites it.
- GitHub disables scheduled workflows in public repositories after 60 days without repository activity.

## Manual releases

Prepare a manual release in a pull request that does not change `composer.lock`. The tag workflow then does not run, and you tag the merged commit yourself.

If the release also needs a new lock (for example after a `composer.json` change), merge it anyway and expect **Automated Release Tag** to fail once: it will not tag a version change it did not prepare. Tag the merged commit by hand, following `.agents/skills/release/SKILL.md`, and leave the failed run as it is.

## If a release does not happen

See `.agents/skills/release/SKILL.md`. If a prepared version merged but was not tagged, later runs stop bumping (`Version::VERSION` no longer matches the latest tag) until someone releases it.

## Third-party actions

All are pinned to a commit SHA and Dependabot proposes updates: `actions/checkout`, `actions/upload-artifact`, `actions/download-artifact`, `actions/create-github-app-token`, `shivammathur/setup-php` and `step-security/harden-runner`. The allow-list is in `tools/WorkflowPolicy.php`.
