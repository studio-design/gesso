<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\Symfony;

use Closure;
use Studio\Gesso\Internal\Diagnostics;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

use function is_array;

/**
 * @internal GessoBundle registers it on `kernel.terminate` when `symfony.auto_assert`
 *           or `symfony.auto_validate_request` is on; the ValidatesOpenApiExchanges
 *           trait supplies the test that validates. `kernel.terminate`, because an
 *           exception thrown from `kernel.response` is caught by HttpKernel::handle()
 *           and turned into a 500, while one from terminate() reaches the test.
 */
final class ExchangeListener
{
    /**
     * Process-wide because API Platform's test client reboots the kernel,
     * and with it this service, between requests.
     *
     * @var null|Closure(Request, Response, bool, bool, bool|string): void
     */
    private static ?Closure $validate = null;

    /** @var null|Closure(): void */
    private static ?Closure $begin = null;
    private static bool $offNoted = false;

    public function __construct(
        private readonly bool $validateRequest,
        private readonly bool $assertResponse,
        private readonly bool|string $dummyCredentials,
    ) {}

    public function __invoke(TerminateEvent $event): void
    {
        if (self::$validate !== null) {
            (self::$validate)($event->getRequest(), $event->getResponse(), $this->validateRequest, $this->assertResponse, $this->dummyCredentials);
        }
    }

    /**
     * @param null|Closure(): void $begin
     * @param null|Closure(Request, Response, bool, bool, bool|string): void $validate
     */
    public static function listen(?Closure $begin, ?Closure $validate): void
    {
        self::$begin = $begin;
        self::$validate = $validate;
    }

    /**
     * Print the both-switches-off NOTE once per process when the kernel has no
     * listener.
     */
    public static function noteWhenNotListening(EventDispatcherInterface $dispatcher): void
    {
        if (self::$offNoted) {
            return;
        }
        foreach ($dispatcher->getListeners(KernelEvents::TERMINATE) as $listener) {
            if ($listener instanceof self || (is_array($listener) && $listener[0] instanceof self)) {
                return;
            }
        }
        self::$offNoted = true;
        Diagnostics::stderr(
            "[Gesso] NOTE: ValidatesOpenApiExchanges is in use but symfony.auto_assert and symfony.auto_validate_request are both off; no exchange is validated.\n",
        );
    }

    public static function reset(): void
    {
        self::$begin = null;
        self::$validate = null;
        self::$offNoted = false;
    }

    /**
     * On `kernel.request` before any listener that can throw, so a request
     * that never reaches `kernel.terminate` still spends the test's
     * next-request opt-outs.
     */
    public function onRequest(RequestEvent $event): void
    {
        if (self::$begin !== null && $event->isMainRequest()) {
            (self::$begin)();
        }
    }
}
