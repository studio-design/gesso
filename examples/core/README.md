# Core quickstart

From `examples/core` in a Gesso checkout, run the example against the local
library through its Composer path repository.

```bash
composer install
composer test
```

Expect one validated response and zero skips. The test requires `Success`
and prints a JSON diagnostic on a skip or mismatch. To use the published
package in your own project, follow the [Core guide](../../docs/quickstarts/core.md).
