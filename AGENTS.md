# AGENTS.md

Guidance for AI coding agents (and humans) working in this repository.

`curentis/openfga-php` is a public PHP library. The repository is <https://github.com/curentis/openfga-php>. Run all commands from the repository root.

## Golden rules

1. **When in doubt, ask the human. Do not assume.**
2. TDD: failing test → minimal code → green → commit.
3. Never hand-edit `src/Model/**` — run `composer codegen`.
4. Never weaken quality gates to make CI pass.
5. GitHub Actions: allow-list in `tools/WorkflowPolicy.php`; pin full commit SHAs with `# vX.Y.Z`.
6. Never commit secrets or `.env` files.
7. Public API = not marked `@internal`; keep backward compatible within a major version.

## Commands

| Purpose | Command |
|---|---|
| Install | `composer install` |
| Full gate | `composer check` |
| Bootstrap gate (no workflows) | `composer check:bootstrap` |
| Unit tests | `composer test:unit` |
| Integration | `docker compose -f docker-compose.test.yml up -d && composer test:integration` |
| Workflow policy | `composer workflows` |

## Git and pull requests

- Branch from `main`, named after the work: `fix/…`, `feat/…`, `chore/…`, `docs/…`, `ci/…`. Never a random or generated name.
- Commit with a GitHub no-reply email address.
- Conventional Commits for commit messages and PR titles. `main` accepts squash merges only, and requires the `gate` check, so do not rename that job.
- Add user-visible changes to `CHANGELOG.md` under `## [Unreleased]`.
- Keep code and security reviews local: do not post findings as PR comments or commit them.
- This repository is public. Do not describe an unfixed vulnerability in an issue, PR, commit message or committed file; see [SECURITY.md](SECURITY.md).
- `chore/auto-dependency-update` belongs to automation. Do not push to it.

## Automation and releases

A weekly workflow updates `composer.lock` and, when nothing else is unreleased, releases a patch. How it works and the owner setup: [docs/automation.md](docs/automation.md).

## Skills

Task guides in `.agents/skills/<name>/SKILL.md`. Before a task, read the one whose `description` matches it.

| Skill | Use for |
|---|---|
| `run-quality-gate` | Verifying a change; what CI runs beyond `composer check` |
| `update-dependencies` | Composer updates and audit findings |
| `release` | Manual releases and automation failures |
| `regenerate-models` | `spec/` and `composer codegen` |
| `openfga-api-sync` | Weekly upstream OpenFGA API review; opens a PR, never merges |

## PHP versions

Supported versions are listed in [SUPPORTED_RUNTIMES.md](SUPPORTED_RUNTIMES.md) and `tools/supported-php-versions.php`. When changing PHP support, update **composer.json**, **ci.yml** matrices, the doc, and run `composer workflows`.
