---
name: update-dependencies
description: Update Composer dependencies, including fixing a composer audit finding. Use when asked to bump packages or when the weekly dependency update workflow fails.
---
# Update dependencies

The weekly workflow (`.github/workflows/dependency-update.yml`, see `docs/automation.md`) does routine updates. Do it by hand when that fails or an advisory cannot wait.

## Steps

1. Branch from `main`, for example `chore/update-symfony`.
2. Resolve the lock. `composer.json` pins the platform to PHP 8.3, so any supported local PHP gives the same result. Keep the lock on Guzzle 7:

   ```bash
   composer update --no-install --no-scripts --no-plugins --with 'guzzlehttp/guzzle:^7.9'
   ```

   To update only some packages, name them after `composer update`.
3. Install and audit:

   ```bash
   composer install
   composer audit --locked --abandoned=ignore
   ```

4. Run the `run-quality-gate` skill.

## Guardrails

- If Composer cannot resolve because of a security advisory, tell the maintainer. Do not turn off advisory blocking.
- Change `composer.json` constraints only when asked. `require` affects every application that installs the SDK.
- Any `composer.json` change stops the automated version bump until a person releases.
- A new major version of a dependency is its own change.
- Do not push to `chore/auto-dependency-update`.
