---
name: regenerate-models
description: Regenerate src/Model from the vendored OpenAPI spec. Use after spec/ or tools/codegen changes, or when composer codegen:check fails.
---
# Regenerate models

`src/Model/**` is generated from `spec/openapi.json`. Never edit it by hand.

## Steps

1. If the spec changed, `spec/SOURCE` must name the matching upstream commit as `openfga/api@<40-character sha>`. No script in this repository fetches or converts the spec, so ask how to obtain it rather than editing it by hand.
2. If schemas were added or removed upstream, rebuild the allow-list in `tools/codegen/schemas.php`, then restore its style:

   ```bash
   php tools/codegen/write-schemas.php
   composer cs:fix
   ```

3. Generate:

   ```bash
   composer codegen
   ```

4. Check:

   ```bash
   composer codegen:check
   ```

   `composer codegen` does not delete files. Remove any model reported as `unexpected committed model`.
5. Review the diff for breaking changes to public classes, then run the `run-quality-gate` skill.

To change what generated code looks like, change `tools/codegen/Generator/` with a test in `tests/Unit/Tools/Codegen/`, then regenerate.
