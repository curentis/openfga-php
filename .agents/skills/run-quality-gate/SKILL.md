---
name: run-quality-gate
description: Run this repository's checks and fix common failures. Use before committing, pushing, opening a pull request, or reporting that a change works.
---
# Run the quality gate

From the repository root:

```bash
composer install
composer check
```

On failure fix the root cause. Do not add baselines or suppressions, or raise a budget, without maintainer approval. `composer cs:fix` fixes style.

## What CI runs beyond `composer check`

| CI step | Local command | Needs |
|---|---|---|
| Advisory audit | `composer audit --locked --abandoned=ignore` | Network |
| 100% line coverage | `composer test:unit:coverage` | pcov or Xdebug |
| Mutation testing (MSI 100) | `composer test:mutation`, after the coverage run | pcov or Xdebug |
| Integration tests | `docker compose -f docker-compose.test.yml up -d`, then `composer test:integration` | Docker |

CI also differs in versions (`.github/workflows/ci.yml`):

- PHP 8.3, 8.4 and 8.5 with locked dependencies; 8.3 and 8.4 with `--prefer-lowest`.
- One Guzzle 8 cell, which skips PHPStan and Psalm.
- Integration against each OpenFGA version in the `openfga` matrix of the `integration` job (now v1.10.0 and v1.23.1), on each PHP version. `docker-compose.test.yml` starts only one server, without a preshared key.

Coverage and mutation run only on PHP 8.3 with locked dependencies. The required check is `gate`.

Report the real output. Say which of these you did not run.
