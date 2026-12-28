<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The suite that run.php measures without validation, with Gesso and with
 * Spectator. Each test sends one JSON request to a new application.
 */
abstract class ExchangeTestCase extends TestCase
{
    /** @var array<string, mixed> the exchange of the document, see documents.php */
    protected array $exchange;

    /** @var list<float> CPU time of this process after each test, in milliseconds */
    private static array $cpu = [];
    private static int $peak = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::notePeak();
        register_shutdown_function(static function (): void {
            self::notePeak();
            $tests = (int) getenv('RIVALS_TESTS');
            file_put_contents(getenv('RIVALS_RESULT'), json_encode([
                'test' => (self::$cpu[$tests - 1] - self::$cpu[0]) / ($tests - 1),
                // What a run pays once: PHPUnit, the first test and the report at the end.
                'once' => self::$cpu[0] + self::cpu() - end(self::$cpu),
                'peak' => self::$peak,
            ], JSON_THROW_ON_ERROR));
        });
    }

    /** @return array<int, array{}> */
    public static function runs(): array
    {
        return array_fill(0, (int) getenv('RIVALS_TESTS'), []);
    }

    #[DataProvider('runs')]
    public function test_exchange(): void
    {
        $this->assertContract($this->json(
            $this->exchange['method'],
            $this->exchange['path'] . '?' . http_build_query($this->exchange['query']),
            json_decode($this->exchange['body'], true),
        ));
    }

    abstract protected function assertContract(TestResponse $response): void;

    protected function setUp(): void
    {
        static $exchange;
        $this->exchange = $exchange ??= json_decode(file_get_contents(dirname(__DIR__) . '/cache/' . getenv('RIVALS_DOCUMENT') . '.exchange.json'), true, flags: JSON_THROW_ON_ERROR);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        self::$cpu[] = self::cpu();
        self::notePeak();
    }

    protected function defineRoutes($router): void
    {
        $router->middleware('api')->match(
            [$this->exchange['method']],
            $this->exchange['template'],
            fn() => response($this->exchange['response'], $this->exchange['status'], ['Content-Type' => 'application/json']),
        );
    }

    /** A library that does not validate would look fast: the same test must fail for each broken exchange. */
    protected function assertBrokenExchangesFail(): void
    {
        $valid = $this->exchange;
        foreach ([...$valid['brokenRequests'], ['response' => $valid['brokenResponse']]] as $broken) {
            $this->exchange = $broken + $valid;

            try {
                $this->test_exchange();
            } catch (AssertionFailedError|ErrorException $e) {
                // Both libraries repeat the message of opis/json-schema.
                $this->assertStringContainsString('The data ', $e->getMessage());

                continue;
            }
            $this->fail('Accepted a broken ' . key($broken));
        }
    }

    /** PHPUnit resets PHP's record of the peak before each test. */
    private static function notePeak(): void
    {
        self::$peak = max(self::$peak, memory_get_peak_usage());
    }

    private static function cpu(): float
    {
        $usage = getrusage();

        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e3 + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e3;
    }
}
