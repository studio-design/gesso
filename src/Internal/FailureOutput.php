<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use Closure;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
use Studio\Gesso\ValidationIssue;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Throwable;

use function array_slice;
use function array_unique;
use function count;
use function explode;
use function implode;
use function json_decode;
use function json_encode;
use function preg_replace;
use function strlen;

/**
 * Composes the assertion failure message every adapter raises, switching on
 * the process-wide {@see ValidationOutput} format so Laravel, Symfony, Pest,
 * and PSR-7 emit the same shape (issue #282, stage 3).
 *
 * Text mode prints one line per issue, led by its failure code and followed
 * by the schema's declaration when the validator could name it:
 *
 *     {header}:
 *     [GSO212] {message} (schema: front.json#/components/schemas/Pet)
 *     Reproduce: {curl}
 *
 * Agent mode (v3 vision item A2) packs every field an agent needs onto the
 * issue line, so a wrapper that keeps the failure message verbatim (such as
 * laravel/pao) still carries it; no pretty-printed JSON, no ANSI. The code,
 * location and reason come first, so they survive a runner that cuts the
 * message (PHPUnit 13.5 `--details-limit`):
 *
 *     [GSO212] {message} | response GET /v1/pets 200 application/json schema=/items/type origin=front.json#/components/schemas/Pet actual=1 expected="string"
 *     Context: {header}
 *     Reproduce: {curl}
 *     Explain: vendor/bin/gesso explain GSO212
 *     Other codes: GSO211
 *
 * Agent mode prints at most `validation.max_errors` issues per result and
 * ends the list with `... N more` instead of dropping the rest silently.
 * When the validator may have stopped collecting at its cap
 * ({@see OpenApiValidationResult::isTruncated()}), both modes end with
 * `... possibly more (raise validation.max_errors to see all)`, or
 * `... N more, possibly others (...)` in agent mode when it also hid N lines.
 *
 * Json mode keeps the one-line header for humans and replaces the rest with
 * the versioned document (the curl command moves into `reproduce_command`,
 * so no separate `Reproduce:` line is emitted). Under a detected coding
 * agent the document is one line:
 *
 *     {header}:
 *     {JsonValidationResultRenderer::render($result, $curl)}
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class FailureOutput
{
    private function __construct() {}

    /**
     * @param string $header adapter-specific prefix without the trailing
     *                       colon, e.g. `OpenAPI schema validation failed for GET /v1/pets (spec: front)`
     * @param Closure(): string $reproduceCommand built lazily so request
     *                                            body streams are only touched when a failure is actually
     *                                            being reported
     * @param null|string $cause one line naming what broke the application;
     *                           it goes on the first line of the message
     */
    public static function compose(
        string $header,
        OpenApiValidationResult $result,
        Closure $reproduceCommand,
        ?string $cause = null,
    ): string {
        $command = self::reproduction($reproduceCommand);
        $lines = self::taggedLines($result);
        if ($cause !== null) {
            if (ValidationOutput::format() === ValidationOutputFormat::Agent) {
                // Agent mode leads with the issue line, not the header.
                $lines[0] .= "; {$cause}";
            } else {
                $header .= "; {$cause}";
            }
        }
        if (ValidationOutput::format() === ValidationOutputFormat::Json) {
            return "{$header}:\n" . self::document($result, $command);
        }

        return self::assemble($header, $lines, $command, [$result]);
    }

    /**
     * Composes a failure message for an exchange-style assertion that
     * validated several results at once (PSR-7 request + response).
     *
     * Text mode keeps the merged shape: every tagged issue line
     * prefixed with its side label, one trailing `Reproduce:` line. Agent
     * mode labels only the `... N more` lines, because an issue line starts
     * with its code and names the side in its context. Json mode
     * emits one labelled document per FAILING side — each block after a
     * `[{label}]` line parses standalone against the documented schema, and
     * all blocks share the same `reproduce_command` (the command reproduces
     * the whole exchange):
     *
     *     {header}:
     *     [request]
     *     {document}
     *     [response]
     *     {document}
     *
     * @param array<string, OpenApiValidationResult> $sides label => result,
     *                                                      in output order
     * @param Closure(): string $reproduceCommand see {@see compose()}
     */
    public static function composeExchange(
        string $header,
        array $sides,
        Closure $reproduceCommand,
    ): string {
        $command = self::reproduction($reproduceCommand);
        if (ValidationOutput::format() === ValidationOutputFormat::Json) {
            $blocks = '';
            foreach ($sides as $label => $result) {
                if ($result->isValid()) {
                    continue;
                }

                $blocks .= "[{$label}]\n" . self::document($result, $command);
            }

            return "{$header}:\n{$blocks}";
        }

        $lines = [];
        foreach ($sides as $label => $result) {
            $lines = [...$lines, ...self::taggedLines($result, "[{$label}] ")];
        }

        return self::assemble($header, $lines, $command, $sides);
    }

    /**
     * @param list<string> $lines
     * @param array<array-key, OpenApiValidationResult> $results
     */
    private static function assemble(string $header, array $lines, ?string $command, array $results): string
    {
        $body = implode("\n", $lines);
        $reproduce = 'Reproduce: ' . ($command ?? CurlCommandFormatter::OMITTED);

        return ValidationOutput::format() === ValidationOutputFormat::Agent
            ? "{$body}\nContext: {$header}\n{$reproduce}" . self::explainHint($results)
            : "{$header}:\n{$body}\n{$reproduce}";
    }

    /** The JSON document, on one line under a detected coding agent (issue #692). */
    private static function document(OpenApiValidationResult $result, ?string $command): string
    {
        $document = JsonValidationResultRenderer::render($result, $command);

        return AgentEnvironment::detected()
            ? json_encode(json_decode($document, flags: JSON_THROW_ON_ERROR), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n"
            : $document;
    }

    /** @param Closure(): string $build */
    private static function reproduction(Closure $build): ?string
    {
        // A platform quoting limit or an unreadable request must never
        // replace the original assertion failure.
        try {
            $command = $build();
        } catch (Throwable) {
            return null;
        }

        return $command === CurlCommandFormatter::OMITTED || strlen($command) > CurlCommandFormatter::MAX_COMMAND_BYTES ? null : $command;
    }

    /**
     * One line per issue, led by its failure code (`[GSO212] [/name] ...`).
     * `issues()` mirrors `errors()` one-to-one, so text-mode messages are
     * unchanged; agent mode appends the operation and schema context, and lines
     * past the `validation.max_errors` budget collapse into one `... N more`
     * line. Text mode renders every issue the validator returned, because an
     * adapter's own cap (Laravel config, `openApiMaxErrors()`) can exceed the
     * process-wide budget.
     *
     * @return list<string>
     */
    private static function taggedLines(OpenApiValidationResult $result, string $label = ''): array
    {
        $agent = ValidationOutput::format() === ValidationOutputFormat::Agent;
        $issues = $result->issues();
        $budget = ValidationPolicyDefaults::maxErrors();
        $shown = $agent && $budget > 0 ? array_slice($issues, 0, $budget) : $issues;

        $lines = [];
        foreach ($shown as $issue) {
            $code = $issue->code();
            $parts = $code === null ? [] : [FailureCatalogue::tag($code)];
            if ($agent) {
                $lines[] = implode(' ', [...$parts, self::oneLine($issue->message), '|', ...self::agentContext($issue)]);

                continue;
            }
            $parts[] = $issue->message;
            $origin = self::origin($issue);
            if ($origin !== null) {
                $parts[] = "(schema: {$origin})";
            }
            $lines[] = $label . implode(' ', $parts);
        }

        $omitted = count($issues) - count($shown);
        if ($result->isTruncated()) {
            $lines[] = $label . ($omitted > 0 ? "... {$omitted} more, possibly others" : '... possibly more') . ' (raise validation.max_errors to see all)';
        } elseif ($omitted > 0) {
            $lines[] = "{$label}... {$omitted} more";
        }

        return $lines;
    }

    /**
     * `request|response`, method, path, status, content type, then the
     * schema pointer, its origin and value excerpts when the validator
     * reported them.
     *
     * @return list<string>
     */
    private static function agentContext(ValidationIssue $issue): array
    {
        $parts = [explode('.', $issue->category, 2)[0]];
        foreach ([$issue->method, $issue->path, $issue->statusCode, $issue->contentType] as $value) {
            if ($value !== null && $value !== '') {
                $parts[] = $value;
            }
        }
        foreach (['schema' => $issue->schemaPointer, 'origin' => self::origin($issue), 'actual' => $issue->actual, 'expected' => $issue->expected] as $key => $value) {
            if ($value !== null) {
                $parts[] = $key . '=' . self::oneLine($value);
            }
        }

        return $parts;
    }

    /** `file#pointer`, or `#pointer` when the file is unknown. */
    private static function origin(ValidationIssue $issue): ?string
    {
        $origin = $issue->schemaOrigin;

        return $origin === null ? null : ($origin->file ?? '') . '#' . $origin->pointer;
    }

    /** Collapse line breaks and tabs so one issue stays on one line. */
    private static function oneLine(string $value): string
    {
        return preg_replace('/[\r\n\t]+/', ' ', $value) ?? $value;
    }

    /**
     * The `Explain:` line names the first failure code. The others go on
     * their own line, so the command can be pasted into any shell.
     *
     * @param array<array-key, OpenApiValidationResult> $results
     */
    private static function explainHint(array $results): string
    {
        $codes = [];
        foreach ($results as $result) {
            foreach ($result->issues() as $issue) {
                $code = $issue->code();
                if ($code !== null) {
                    $codes[] = $code;
                }
            }
        }
        if ($codes === []) {
            return '';
        }

        $codes = array_unique($codes);
        $others = array_slice($codes, 1);

        return "\nExplain: vendor/bin/gesso explain {$codes[0]}" . ($others === [] ? '' : "\nOther codes: " . implode(', ', $others));
    }
}
