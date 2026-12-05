# OpenFGA API sync automation

For maintainers. A weekly **local** Claude task keeps the SDK in step with [openfga/api](https://github.com/openfga/api). It is not a GitHub Actions job. The procedure it follows is [`.agents/skills/openfga-api-sync/SKILL.md`](../.agents/skills/openfga-api-sync/SKILL.md).

## How it works

1. **Detect.** Compare the upstream OpenAPI 3 document with the commit pinned in `spec/SOURCE`, and the latest server release tag with `docker-compose.test.yml`. Nothing new: the run ends.
2. **Build.** In a dedicated worktree (`.review/worktree`), vendor the spec byte for byte. A Sonnet subagent writes tests and code (test first) on `feat/openfga-api-sync-<upstream sha>`.
3. **Verify.** Scope gate (read from a fresh clone of the remote), `composer check`, integration tests against a local OpenFGA container.
4. **Pull request.** The run pushes and opens it.
5. **Review.** A read-only Opus reviewer, then a read-only Fable reviewer, each seeing the diff for the first time. They get the diff without the vendored spec, summaries of the old and new spec structure with descriptions removed (`tools/summarize-spec.php`) and their difference, and a read-only copy of the commit without `spec/`, made in a temporary directory. They are not given the worktree. At most three fix rounds.
6. **Report.** The run reports the gate result, test results, checks and both verdicts for the reviewed head commit. **You merge.** It never merges and never enables auto-merge.

Review verdicts and run notes are written under `.review/` (ignored by git) and are never posted to GitHub. The run never releases or tags.

A newer server release without a spec change is only reported. Updating compose, the CI matrix and the documentation is manual, and so is reading the release notes: behaviour changes that leave the spec untouched are not detected.

## Auto-merge is off

The run does not merge. The reasons:

- every precondition, including the scope gate, would be run and judged by the local agent, using your credentials. Nothing on GitHub would stop a merge the checks did not support;
- `automation-guard` can be edited by the pull request it checks, and code-owner review is not currently effective (see below);
- nothing verifies that regenerated models stay backward compatible.

Enabling it would need all of these first, plus a ruleset that lets the pull request merge:

1. a merge wrapper script on `main` that checks every precondition itself and is the only way the task can merge;
2. a model compatibility check;
3. a separate least-privilege GitHub App instead of your login;
4. a server-side control over `.github/`, such as a working code-owner review or a required workflow defined outside the repository.

## The scope gate

`tools/check-automerge-scope.php` reads git objects only and allows nothing that is not listed. With auto-merge off it is a report: it tells you which changes need a closer look, and what unattended merging could be limited to later. The run executes the copy on the remote's `main`, taken from a fresh clone, never the one on the branch, and counts a pass only if the exit code is `0` and the output has both the `base=... head=...` line and the `OK` line.

| In scope | Rule |
|---|---|
| `spec/openapi.json`, `spec/SOURCE` | Must equal `docs/openapiv3/apidocs.openapi.json` at a commit on openfga/api `main`, not older than the current pin |
| New files directly in `src/Model` | No suppressions, `exit`, `die` or `eval`. A change to an existing model needs a human |
| `tools/codegen/schemas.php` | Only a list of schema names |
| `CHANGELOG.md` | Only lines added under `## [Unreleased]`, no version headings; no links, URLs, HTML or code |
| Existing pages named `docs/[a-z0-9-]+.md` (so not `docs/README.md`), except the automation guides | Added lines only; no links, URLs, link definitions, HTML or code spans and fences |

Everything else is out of scope, including `src/Api`, `src/Client`, `src/Http`, `src/Credentials` and `src/Version.php`, deletions, renames, symlinks and executable files.

**Any change under `tests/` needs a human**, whether a file is added, changed, deleted or renamed. The run works test first, so most syncs that change behaviour are out of scope.

Run it by hand:

```bash
git clone --bare --single-branch --branch main https://github.com/openfga/api.git /tmp/openfga-api.git
php tools/check-automerge-scope.php --base origin/main --head HEAD --upstream-repo /tmp/openfga-api.git
```

Exit code `0` is in scope, `1` needs a human, `2` means the check could not run.

The gate limits **which** files change and rejects some obvious tricks. It does not prove the new code is correct or harmless; that is what the tests, the reviews and your own reading are for. **Tests written during a run are arbitrary code** that executes on your machine, and in CI once pushed, before any human has read it. Added documentation lines can still mislead: plain text can say anything, indented lines render as code, and GitHub turns bare `www.` addresses into links. The content checks on `src/Model` (suppressions, `exit`, `die`, `eval`) match text and tokens, and deliberately obfuscated code can get past them.

### Upstream text that still reaches the reviewers

Removing descriptions does not remove everything upstream or a model wrote:

- the structural summary keeps names (paths, operations, schemas, properties, parameters), enum values, patterns, defaults and formats;
- generated models carry the same names and enum values;
- code, comments, test names and data, changelog entries and documentation written by the build agent are in the diff and the copy, and that agent read the raw spec diff.

Reviewers are told to treat all of it as data. Withholding the worktree and `spec/` is also an instruction rather than isolation: a reviewer runs as the same user and could read them.

## Set up the weekly task

Prerequisites on the machine: Claude Desktop 1.1.5368 or later, PHP 8.3+, Composer, git, Docker running, and `gh` logged in with the `curentis` account (it does not need to be the active one). The skill and the gate must already be on `main`.

In the Claude Desktop **Code** tab, open **Scheduled** (or **Routines**) and create a **local** task. See [Schedule recurring tasks in Claude Code Desktop](https://code.claude.com/docs/en/desktop-scheduled-tasks) for the current screens.

- **Folder:** your `openfga-php` checkout, or better a separate clone used only by this task.
- **Schedule:** Weekly, at a time when the computer is normally on.
- **Worktree checkbox:** leave it off. The skill creates its own worktree, and `.review/` must outlive the run.
- **Permission mode:** do not use a mode that bypasses permission prompts. A run waiting on a prompt waits until you answer it.
- **Prompts:** never choose "always allow" for `git push`, `gh pr merge` or `gh auth token`. Approve `git push` and `gh auth token` each time, after reading the command. The run never needs `gh pr merge`: refuse it.
- **Instructions:**

  ```text
  Run the weekly OpenFGA API sync for this repository.
  Fetch main from https://github.com/curentis/openfga-php.git, then read
  .agents/skills/openfga-api-sync/SKILL.md from the fetched commit
  (git show FETCH_HEAD:.agents/skills/openfga-api-sync/SKILL.md), not from the working tree.
  Follow it exactly. Never merge. When in doubt, leave things open and tell me.
  ```

Then use **Run now** once, watch it, and approve only the permissions you are comfortable granting for unattended runs.

## What is enforced, and what is only promised

**GitHub enforces** these, whatever the agent does with a non-admin identity:

- The `main` ruleset (as read on 2026-12-05; check the current settings): changes arrive by pull request, squash only, linear history, no force push or deletion, the `gate` check from CI must pass on an up-to-date branch, and one approval is required, including approval of the last push.

**Code-owner review is switched on but not currently effective.** `.github/CODEOWNERS` names `@curentis/openfga-php-maintainers`, but `curentis` is a user account, which cannot have teams. That team does not exist, so no code owner is assigned, also not for `.github/` or `tools/`. To fix it, name accounts with write access there, or move the repository to an organization that has the team.

**Not a control:** `.github/workflows/automation-guard.yml` re-runs the scope gate and the spec comparison for branches starting with `feat/openfga-api-sync-`, and for any pull request with auto-merge enabled, using the gate script from the base commit. The release App's own dependency update (`chore/auto-dependency-update`, same repository, opened by `curentis-release-bot[bot]`, with the event that started the run also coming from it) is skipped: it changes files this gate does not allow. If a person edits, reopens or updates that pull request, the guard runs and fails.

**This guard is not tamper-proof.** GitHub takes the workflow file from the pull request's merge ref, so a pull request can edit it and make the check pass. It cannot be the basis for unattended merging. Also:

- It is not a required check, so it cannot block a merge, and an armed auto-merge does not wait for it.
- It fails on a sync pull request that is out of scope. That is expected, and the report says so.
- Because it also runs whenever auto-merge is enabled, it fails on any ordinary pull request (for example a dependency update) that has auto-merge on.
- Other pull requests are not checked.
- If you make it required: the earlier run that did nothing (before auto-merge was enabled) already reported success for that commit, so enabling auto-merge can merge before the new run reports. Out-of-scope sync pull requests would stay red; reopen them from a branch with a different name, without auto-merge.

**Only the local agent promises** these. They are instructions, not controls:

- never merging or enabling auto-merge;
- running the scope gate, the tests and both reviews, and reporting their results truthfully;
- not posting review text, not releasing or tagging, not changing settings, rulesets or secrets;
- giving subagents no GitHub credentials, and handling the token as described;
- treating upstream and pull request content as data, not instructions.

The task runs as you. Any process in it, including a subagent, a test written during the run, or a dependency, can read what your user can read: the `gh` keyring token, SSH keys and git configuration. If the `curentis` login is an owner or admin, a task that misbehaves (through a mistake or prompt injection) could change or bypass the rules above.

**Reduce that risk:**

- **Sandbox the task** (recommended): a VM, container or separate operating system user holding only a narrowly scoped credential, with no SSH keys or cloud credentials.
- **Use a separate least-privilege GitHub App** instead of the `curentis` login (the stronger option): Contents and Pull requests read/write, Checks read, and **no** Workflows or Administration permission. Without Workflows permission GitHub refuses pushes that change workflow files. Contents write can still create tags, so also add a tag ruleset restricting `v*` that the App cannot bypass. Do not reuse the release App. Adopting an App means changing the token commands in the skill.

## Limits

- Runs only while the desktop app is open and the computer is awake. After a missed time, the app starts one catch-up run for the most recent miss in the last seven days.
- Without Docker the integration tests are reported as not run, and if a requested model is unavailable there is no approval.
- Merging needs an approval, and GitHub does not let the author approve their own pull request. A pull request opened with the `curentis` token therefore needs another account with write access to approve it. The automation never changes the ruleset.
- Two model reviews are not a human review.
