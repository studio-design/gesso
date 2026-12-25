# Coverage HTML Output

`studio-design/gesso` can emit a single self-contained HTML
report via `coverage.report_output['html']` in `gesso.php` or the `--report=html:<path>`
flag on `gesso coverage:merge`. The file is intended for human review (PR
comments, CI artifact preview, offline inspection).

A sample document is committed in the repository at [`docs/samples/coverage.html`](https://github.com/studio-design/gesso/blob/main/docs/samples/coverage.html).

## Design choices

- **Single file.** Inline CSS, no JavaScript, no external assets. Drops cleanly
  as a CI artifact and renders offline in any modern browser.
- **`<details>`/`<summary>` for per-endpoint detail.** Reviewers can expand only
  the endpoints they care about without depending on JavaScript.
- **In-page anchor links.** The top-level endpoint list links to per-endpoint
  detail sections so reviewers can jump directly to interesting rows.
- **Safe escaping.** All spec-derived strings (paths, operation IDs, skip
  reasons, content types) pass through
  `htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` so hostile
  spec content cannot inject markup.
- **State markers.** Each endpoint or response row carries a `state-<value>`
  CSS class so styling can be customised without changing the renderer.
  Endpoint-level classes mirror `EndpointCoverageState`: `state-all-covered`,
  `state-partial`, `state-uncovered`, `state-request-only`. Response-row
  classes mirror `ResponseCoverageState`: `state-validated`, `state-violated`,
  `state-skipped`, `state-uncovered`. Only `state-uncovered` is shared between
  the two enums. The `state-violated` style rule and the `N violated` summary
  text appear only when a row is violated.
  An [unconstrained](coverage.md#unconstrained-responses) response row also carries the
  `unconstrained` class (dashed border) and reads `validated (unconstrained)`; the summary
  adds `, N unconstrained` when any row is.

## Generating the file

PHPUnit Extension (root `gesso.php`, with
`<bootstrap class="Studio\Gesso\PHPUnit\OpenApiCoverageExtension"/>` in
`phpunit.xml`):

```php
return [
    'spec' => ['base_path' => 'openapi'],
    'coverage' => ['report_output' => ['html' => 'build/coverage.html']],
];
```

Paratest merge CLI:

```bash
vendor/bin/gesso coverage:merge \
  --spec-base-path=openapi \
  --report=html:build/coverage.html
```

## Multiple formats

The `markdown`, `junit`, `json`, and `html` entries of `coverage.report_output` are independent;
setting any combination writes all configured formats. A write failure on one
format does not block the others. Severity follows the existing convention:
subscriber WARN-and-continue, CLI FATAL + exit 1.

**Note on `GITHUB_STEP_SUMMARY`.** The HTML output is *not* appended to
`GITHUB_STEP_SUMMARY` (which is Markdown-only by design; GitHub renders the
file as Markdown, so an HTML payload would be escaped). Use `report_output['html']` for
artifact uploads and `report_output['markdown']` / `github_step_summary` for the Markdown
summary.

## Future extensions

The current shape is intentionally minimal. If a multi-page report (per-spec
files, asset directory) is requested, a separate `html_output_dir` parameter
will be added — `html_output` will continue to mean "single self-contained
file" so existing pipelines do not need to migrate.
