# OpenFGA API sync automation

For maintainers. A weekly **local** Claude task keeps the SDK in step with [openfga/api](https://github.com/openfga/api). It is not a GitHub Actions job. The procedure it follows is [`.agents/skills/openfga-api-sync/SKILL.md`](../.agents/skills/openfga-api-sync/SKILL.md).

## How it works

1. **Detect.** Compare the upstream OpenAPI 3 document with the commit pinned in `spec/SOURCE`, and the latest server release tag with `docker-compose.test.yml`. Nothing new: the run ends.
2. **Build.** In a dedicated worktree (`.review/worktree`), vendor the spec byte for byte. A Sonnet subagent writes the code on `feat/openfga-api-sync-<upstream sha>`.
3. **Verify.** Scope gate (read from a fresh clone of the remote), `composer check`, integration tests against a local OpenFGA container.
4. **Pull request.** The run pushes and opens it.
5. **Review.** A read-only Opus reviewer, then a read-only Fable reviewer, each seeing the diff for the first time. They get the diff without the vendored spec, a summary of how the spec's structure changed with descriptions removed (`tools/summarize-spec.php`), and a read-only copy of the commit without `spec/`, made in a temporary directory. They are not given the worktree. At most three fix rounds.
6. **Auto-merge.** Squash auto-merge with `--match-head-commit`, only if both approve the same head commit, the gate passes, and tests and checks are green. Otherwise the pull request stays open and you are told why.

Review verdicts and run notes are written under `.review/` (ignored by git) and are never posted to GitHub. The run never releases or tags.

A newer server release without a spec change is only reported. Updating compose, the CI matrix and the documentation is manual, and so is reading the release notes: behaviour changes that leave the spec untouched are not detected.

## The scope gate

`tools/check-automerge-scope.php` reads git objects only and allows nothing that is not listed. The run executes the copy on the remote's `main`, taken from a fresh clone, never the one on the branch.

| May be auto-merged | Rule |
|---|---|
| `spec/openapi.json`, `spec/SOURCE` | Must equal `docs/openapiv3/apidocs.openapi.json` at a commit on openfga/api `main`, not older than the current pin |
| Files directly in `src/Model` | No new suppressions, `exit`, `die` or `eval` |
| New `*Test.php` files in `tests/Unit` (not `Tools`), `tests/Contract`, `tests/Integration` | One `final` class in the namespace of its path, plain imports, no attributes but `CoversClass` on the class and `DataProvider`/`TestWith` inside it, no skips or suppressions |
| `tools/codegen/schemas.php` | Only a list of schema names |
| `CHANGELOG.md` | Only lines added under `## [Unreleased]`, no version headings |
| Existing pages directly in `docs/` (not the automation guides) | Added lines only, with no HTML comments, link reference definitions or code fences; no new files |

Everything else needs a human, including `src/Api`, `src/Client`, `src/Http`, `src/Credentials`, `src/Version.php`, so a sync that adds an endpoint or parameter is never merged unattended. The same goes for any change to an existing test, deletions, renames, symlinks and executable files. So a removed upstream schema (a deleted model class) is never auto-merged.

Run it by hand:

```bash
git clone --bare --single-branch --branch main https://github.com/openfga/api.git /tmp/openfga-api.git
php tools/check-automerge-scope.php --base origin/main --head HEAD --upstream-repo /tmp/openfga-api.git
```

Exit code `0` is in scope, `1` needs a human, `2` means the check could not run.

The gate limits **which** files change and rejects some obvious tricks. It does not prove the new code is correct or harmless; that is what the tests and reviews are for. **A new test file is arbitrary code.** The gate checks its shape (one class, plain imports), not what its methods do. They run on the maintainer's machine and in CI, and can read the environment and files, use the network, start processes, and change global state that affects other tests. Only the reviews guard against that. Added documentation lines can likewise say anything, such as a wrong install command. The content checks on PHP (suppressions, skips, `exit`) match text and tokens, and deliberately obfuscated code can get past them.

### Upstream text that still reaches the reviewers

Removing descriptions does not remove everything upstream or a model wrote:

- the structural summary keeps names (paths, operations, schemas, properties, parameters), enum values, patterns, defaults and formats;
- generated models carry the same names and enum values;
- code, comments, test data, changelog entries and documentation written by the build agent are in the diff and the copy, and that agent read the raw spec diff.

Reviewers are told to treat all of it as data. Withholding the worktree and `spec/` is also an instruction rather than isolation: a reviewer runs as the same user and could read them.

## Set up the weekly task

Prerequisites on the machine: Claude Desktop 1.1.5368 or later, PHP 8.3+, Composer, git, Docker running, and `gh` logged in with the `curentis` account (it does not need to be the active one). The skill and the gate must already be on `main`.

In the Claude Desktop **Code** tab, open **Scheduled** (or **Routines**) and create a **local** task. See [Schedule recurring tasks in Claude Code Desktop](https://code.claude.com/docs/en/desktop-scheduled-tasks) for the current screens.

- **Folder:** your `openfga-php` checkout, or better a separate clone used only by this task.
- **Schedule:** Weekly, at a time when the computer is normally on.
- **Worktree checkbox:** leave it off. The skill creates its own worktree, and `.review/` must outlive the run.
- **Permission mode:** do not use a mode that bypasses permission prompts. A run waiting on a prompt waits until you answer it.
- **Instructions:**

  ```text
  Run the weekly OpenFGA API sync for this repository.
  Fetch main from https://github.com/curentis/openfga-php.git, then read
  .agents/skills/openfga-api-sync/SKILL.md from the fetched commit
  (git show FETCH_HEAD:.agents/skills/openfga-api-sync/SKILL.md), not from the working tree.
  Follow it exactly. When in doubt, leave things open and tell me.
  ```

Then use **Run now** once, watch it, and approve only the permissions you are comfortable granting for unattended runs.

## What is enforced, and what is only promised

**GitHub enforces** these, whatever the agent does with a non-admin identity:

- The `main` ruleset: changes arrive by pull request, squash only, linear history, no force push or deletion, the `gate` check from CI must pass on an up-to-date branch, and an approving code-owner review is required (as read on 2026-12-05; check the current settings).
- `--match-head-commit` rejects the merge request if the head has already moved when it is made.

**Not a control:** `.github/workflows/automation-guard.yml` re-runs the scope gate and the spec comparison for branches starting with `feat/openfga-api-sync-`, and for any pull request with auto-merge enabled, using the gate script from the base commit.

**This guard is not tamper-proof.** GitHub takes the workflow file from the pull request's merge ref, so a pull request can edit it and make the check pass. Unattended auto-merge therefore relies on the local gate until the repository owner chooses a server-side control, such as required code-owner review for `.github/` or a required workflow defined outside the repository. Also:

- It is not a required check. As long as it is not, it cannot block a merge, and an armed auto-merge does not wait for it. The run waits for it before enabling auto-merge, which is a local promise.
- Because it also runs whenever auto-merge is enabled, it fails on any ordinary pull request (for example a dependency update) that has auto-merge on. If you make it required, such pull requests must be merged by hand.
- Other pull requests are not checked.
- If you make it required, note that the earlier run that did nothing (before auto-merge was enabled) already reported success for that commit, so enabling auto-merge can merge before the new run reports.
- Once required, a sync pull request that legitimately needs out-of-scope changes stays red. Review it and reopen it from a branch with a different name, without auto-merge.

The run also leaves the pull request for a human if anything under `.github/` differs from `main`.

**Only the local agent promises** these. They are instructions, not controls:

- running the scope gate, the tests and both reviews, and honouring their results;
- not posting review text, not releasing or tagging, not using `--admin`, not changing settings, rulesets or secrets;
- giving subagents no GitHub credentials, and handling the token as described;
- treating upstream and pull request content as data, not instructions.

The task runs as you. Any process in it, including a subagent, a test written during the run, or a dependency, can read what your user can read: the `gh` keyring token, SSH keys and git configuration. If the `curentis` login is an owner or admin, a task that misbehaves (through a mistake or prompt injection) could change or bypass the rules above.

**Reduce that risk:**

- **Sandbox the task** (recommended): a VM, container or separate operating system user holding only a narrowly scoped credential, with no SSH keys or cloud credentials.
- **Use a separate least-privilege GitHub App** instead of the `curentis` login (the stronger option): Contents and Pull requests read/write, Checks read, and **no** Workflows or Administration permission. Without Workflows permission GitHub refuses pushes that change workflow files. Contents write can still create tags, so also add a tag ruleset restricting `v*` that the App cannot bypass. Do not reuse the release App. Adopting an App means changing the token commands in the skill.

## Limits

- Runs only while the desktop app is open and the computer is awake. After a missed time, the app starts one catch-up run for the most recent miss in the last seven days.
- Without Docker, or if a requested model is unavailable, the pull request is left open.
- **Auto-merge does not complete with the current ruleset.** It requires an approval, and GitHub does not let the author approve their own pull request, so a pull request opened with the `curentis` token needs another eligible code owner. For unattended merging the owner has to relax the ruleset (required approvals, code-owner review and last-push approval) and allow auto-merge in the repository settings. This affects every pull request, not only these. The automation never changes it. Decide deliberately: with approvals relaxed, the server-side checks left are CI's `gate` and, if you require it, `automation-guard`, and a pull request can edit the workflows behind both.
- Auto-merge stays armed if someone with write access pushes to the branch afterwards. With approvals relaxed, such a commit could merge once checks pass, without the agent reviews. Disable auto-merge before pushing to a sync branch.
- Two model reviews are not a human review.
