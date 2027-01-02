<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Studio\Gesso\Config\ConfigurationBridge;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Spec\OpenApiSpecResolver;

use function app;
use function is_string;
use function trim;

/**
 * Shared Laravel spec-name resolution for traits that are commonly composed.
 *
 * @internal Framework adapter implementation detail.
 */
trait ResolvesOpenApiSpec
{
    use OpenApiSpecResolver;

    protected function openApiSpec(): string
    {
        $spec = LaravelConfig::get('spec.default');

        if (is_string($spec) && trim($spec) !== '') {
            return $spec;
        }

        return ConfigurationBridge::specSelection(LaravelConfig::get('spec.names'), null)[1] ?? '';
    }

    protected function openApiSpecFallback(): string
    {
        return $this->openApiSpec();
    }

    /** @internal Shared failure prose for an empty resolved spec name. */
    private static function emptySpecMessage(): string
    {
        $message = 'openApiSpec() must return a non-empty spec name, but an empty string was returned. '
        . 'Either add #[OpenApiSpec(\'your-spec\')] to your test class or method, '
        . 'override openApiSpec() in your test class, or set spec.default '
        . 'in gesso.php.';
        $application = app();

        return $application instanceof Application && LaravelConfig::get('spec.base_path') === null
            ? $message . ' ' . GessoConfig::rootSpecSentence($application->basePath())
            : $message;
    }
}
