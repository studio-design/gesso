<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests;

use Studio\Gesso\Internal\AgentEnvironment;

use function putenv;

require __DIR__ . '/../vendor/autoload.php';

// Fixture runs fall back to the inherited GITHUB_STEP_SUMMARY, so on a CI
// runner their coverage reports land in the job summary and can exceed
// GitHub's 1 MiB per-step limit. Isolate the suite from the runner's real
// summary path; tests that exercise the summary supply their own temporary
// path (directly, or through a subprocess environment) after this runs.
putenv('GITHUB_STEP_SUMMARY');
unset($_ENV['GITHUB_STEP_SUMMARY'], $_SERVER['GITHUB_STEP_SUMMARY']);

// The default `auto` validation format renders the compact agent shape when a
// coding agent is detected. Pin "no agent" so failure messages are the same
// whether the suite runs in CI or inside Claude Code, Cursor, Codex, ...
AgentEnvironment::assume(false);
