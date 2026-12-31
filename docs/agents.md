# Coding agents

## Install the skill

Gesso ships an [agent skill](https://agentskills.io/home): instructions that an agent
loads only when a task is about contract tests. It covers the setup, a failing
test, untested responses, the CI gates, and the upgrade from Gesso 2.

With [Laravel Boost](https://laravel.com/docs/boost), run `php artisan boost:install`
and select `studio-design/gesso` when it asks about third-party guidelines and
skills. `php artisan boost:update` brings the copy up to date after an upgrade of
Gesso.

Without Boost, copy the folder. Claude Code reads `.claude/skills`, Codex and
several other agents read `.agents/skills`:

```bash
mkdir -p .claude/skills
cp -R vendor/studio-design/gesso/resources/boost/skills/gesso-openapi-contract-testing .claude/skills/
```

## Or add a section to AGENTS.md

If your agent does not load skills, copy this section into the `AGENTS.md` or
`CLAUDE.md` of your project. Put in the path of your OpenAPI document and, if you
use Pest, `vendor/bin/pest` instead of `vendor/bin/phpunit`:

```markdown
## API contract tests (Gesso)

- `openapi/petstore.json` is the source of truth. When a contract test fails, fix the application code. Change the document only when the task says that the API itself changes.
- Settings live in `gesso.php`. `phpunit.xml` only registers the extension.
- Each failure starts with a code such as `GSO212`. Run `vendor/bin/gesso explain GSO212` for causes and fixes.
- To list documented responses that no test covers, run `GESSO_CONSOLE_OUTPUT=uncovered_only vendor/bin/phpunit`. To scaffold tests for them, see `vendor/bin/gesso stubs --help`.
- To fail CI on untested responses, set `coverage.min_coverage.response` in `gesso.php`. To gate only what a pull request changes, see `vendor/bin/gesso coverage:gate --help`.
- Finish with a full `vendor/bin/phpunit` run and check its process exit code. A filtered run skips thresholds. With Pest TIA, use `vendor/bin/pest --no-tia` for this run.
- After parallel tests, run `vendor/bin/gesso coverage:merge` to evaluate the gates. Give the workers and merge the same fresh `GESSO_RUN_ID`.
```

## What an agent sees

Nothing needs to be switched on. When the tests run under a
[detected agent](setup.md#agent-failure-output), each problem is one line that starts
with its failure code, and the coverage report is one
[summary line](coverage.md#summary-mode).

## Verify a change before reporting success

Check that the expected response was actually validated. In the
[Core example](quickstarts/core.md), the assertion requires `Success` because
`isValid()` also accepts `Skipped`.

| How you ran the tests | What to check |
| --- | --- |
| A filter or group | Run the whole suite. A [focused run](recipes/focused-rerun.md) leaves the previous coverage JSON in place. |
| Pest with [Test Impact Analysis](https://pestphp.com/docs/tia) | A spec-only edit can replay past results. Use `vendor/bin/pest --no-tia` for the full run if your version supports TIA. |
| [Parallel workers](parallel.md#workflow) | Give the workers and the merge step the same unique `GESSO_RUN_ID` and sidecar directory. Check both exit codes. The merge evaluates coverage thresholds. |
| PHPUnit with `--json` | Check the process exit code. PHPUnit can write `outcome.shellExitCode` as 0 before Gesso fails a gate on stderr. |

For a pull request, use a coverage report written by this run. To check
both the contract and the exact response declaration, set
`coverage.spec_digest` to `true` and `coverage.report_output.json` to
`build/coverage.json` in `gesso.php`. This example assumes a clean CI
workspace, a single-file spec and `origin/main` as the base.

```bash
set -e
mkdir -p build
git show origin/main:openapi/petstore.json > build/base.json
vendor/bin/phpunit
vendor/bin/gesso coverage:gate \
  --base-spec=build/base.json --spec=openapi/petstore.json \
  --coverage=build/coverage.json \
  --require-spec-digest --require-direct-validation
```

For a split spec, [check out the base tree](coverage-gate.md) so its local
references resolve. The [two extra checks](coverage-gate.md#stricter-checks)
catch a report from a different contract (`GSO412`) and a changed declaration
such as `default` covered only through a `200` (`GSO411`). A digest cannot tell
whether the application code changed. Regenerate the report even for a
code-only edit.

## Documentation for agents

The documentation of the installed version is in
`vendor/studio-design/gesso/docs/`. On the web, every page is also served as
Markdown, and [llms.txt](https://studio-design.github.io/gesso/3.x/llms.txt) is the
index.

Two pages have advice for a single task:
[rerunning the tests behind a change](recipes/focused-rerun.md#for-a-coding-agent) and
[regenerating a baseline](baseline.md#regenerating-under-a-coding-agent).
