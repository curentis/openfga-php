# AGENTS.md

Shared instructions for any AI coding agent (and any new contributor) working in this repository.

## What this is

`curentis/openfga-php` is a PHP SDK for [OpenFGA](https://openfga.dev). It is a **library**. This repository is public: <https://github.com/curentis/openfga-php>. Run all commands from the repository root.

## Layout

| Path | Contents |
|---|---|
| `src/Client/` | Client and its helpers |
| `src/Api/` | OpenFGA HTTP API operations |
| `src/Http/` | Transport and retries |
| `src/Credentials/` | API token and OAuth2 authentication |
| `src/Exception/` | Exception hierarchy |
| `src/Observability/` | Logging and events |
| `src/Model/` | Generated from `spec/`. Never edit by hand |
| `src/Version.php` | SDK version, bumped on release |
| `spec/` | Vendored OpenFGA OpenAPI spec and its pinned commit |
| `tools/` | Code generator, release automation and policy checks |
| `tests/` | Unit, contract, integration and architecture suites |
| `docs/` | User guides and automation notes |
| `.agents/skills/` | Step-by-step task guides (Agent Skills format) |

## Golden rules

1. **When in doubt, ask the human. Do not assume.**
2. TDD: failing test → minimal code → green → commit.
3. Never hand-edit `src/Model/**` — run `composer codegen`.
4. Never weaken quality gates to make CI pass.
5. GitHub Actions: allow-list in `tools/WorkflowPolicy.php`; pin full commit SHAs with `# vX.Y.Z`.
6. Public API = not marked `@internal`; keep backward compatible within a major version.
7. Do not merge a pull request or enable auto-merge unless the maintainer asks.

## Setup and verification

| Purpose | Command |
|---|---|
| Install | `composer install` |
| Full gate | `composer check` |
| Bootstrap gate (no workflows) | `composer check:bootstrap` |
| Unit tests | `composer test:unit` |
| Integration | `docker compose -f docker-compose.test.yml up -d && composer test:integration` |
| Workflow policy | `composer workflows` |

Run `composer check` before saying a change is done, and report its real result. CI runs more than this: see the `run-quality-gate` skill.

## Security rules

This SDK carries credentials and returns authorization decisions. Treat these as hard rules.

- Never log, print or put into an exception message an API token, OAuth token, client secret, client assertion or private key.
- Never commit secrets, real credentials or `.env` files.
- A change to authentication, retries or check results needs a test that asserts the exact expected value from the documented behaviour.
- Do not add runtime dependencies without a clear need.
- Do not describe an unfixed vulnerability in an issue, PR, commit message or committed file; see [SECURITY.md](SECURITY.md).
- Keep code and security reviews local: do not post findings as PR comments or commit them.

## Git and pull requests

- Branch from `main`, named after the work: `fix/…`, `feat/…`, `chore/…`, `docs/…`, `ci/…`. Never a random or generated name.
- Commit with a GitHub no-reply email address.
- Conventional Commits for commit messages and PR titles.
- `main` accepts squash-merged pull requests only, with the `gate` check passing on an up-to-date branch. The check is matched by job name, so do not rename that job.
- No review is enforced on GitHub, so read the diff before merging: see [docs/automation.md](docs/automation.md#5-branch-rules-on-main).
- `chore/auto-dependency-update` belongs to automation. Do not push to it.

## Releases and changelog

- Add user-visible changes to `CHANGELOG.md` under `## [Unreleased]`.
- A weekly workflow updates `composer.lock` and, when nothing else is unreleased, releases a patch. How it works and the owner setup: [docs/automation.md](docs/automation.md).
- Manual releases: see the `release` skill.

## Gotchas

- An entry under `## [Unreleased]` stops the automatic patch release until someone releases by hand.
- `composer check` does not run integration tests, coverage, mutation tests or the lowest-dependency matrix. CI does.
- Supported PHP versions are listed in [SUPPORTED_RUNTIMES.md](SUPPORTED_RUNTIMES.md) and `tools/supported-php-versions.php`. When changing PHP support, update **composer.json**, **ci.yml** matrices and the doc, then run `composer workflows`.
- `automation-guard` is advisory and shows red on out-of-scope pull requests that have auto-merge on; see [docs/openfga-api-automation.md](docs/openfga-api-automation.md).

## Skills

Task guides in `.agents/skills/<name>/SKILL.md`. Before a task, read the one whose `description` matches it.

| Skill | Use for |
|---|---|
| `run-quality-gate` | Verifying a change; what CI runs beyond `composer check` |
| `update-dependencies` | Composer updates and audit findings |
| `release` | Manual releases and automation failures |
| `regenerate-models` | `spec/` and `composer codegen` |
| `openfga-api-sync` | The weekly sync with openfga/api |
