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
- Finish with a full `vendor/bin/phpunit` run. Coverage thresholds are not evaluated with `--filter`.
```

## What an agent sees

Nothing needs to be switched on. When the tests run under a
[detected agent](setup.md#agent-failure-output), each problem is one line that starts
with its failure code, and the coverage report is one
[summary line](coverage.md#summary-mode).

## Documentation for agents

The documentation of the installed version is in
`vendor/studio-design/gesso/docs/`. On the web, every page is also served as
Markdown, and [llms.txt](https://studio-design.github.io/gesso/3.x/llms.txt) is the
index.

Two pages have advice for a single task:
[rerunning the tests behind a change](recipes/focused-rerun.md#for-a-coding-agent) and
[regenerating a baseline](baseline.md#regenerating-under-a-coding-agent).
