<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Coverage;

use const JSON_THROW_ON_ERROR;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_keys;
use function array_map;
use function json_decode;
use function json_encode;
use function range;
use function sprintf;

/**
 * Issue #1015: each selected response declaration maps to the test methods
 * that validated it.
 */
final class TestIndexTrackerTest extends TestCase
{
    private const string SPEC = 'test-index';

    protected function setUp(): void
    {
        parent::setUp();
        OpenApiCoverageTracker::resetCurrent();
        TestIndexTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        OpenApiSpecLoader::configure(__DIR__ . '/../../fixtures/specs');
    }

    protected function tearDown(): void
    {
        OpenApiCoverageTracker::resetCurrent();
        TestIndexTracker::resetCurrent();
        OpenApiSpecLoader::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideA_malformed_state_is_rejected_before_any_of_it_appliesCases(): iterable
    {
        $valid = static fn(array $test): array => ['version' => 1, 'specs' => ['api' => ['withoutTest' => 0, 'responses' => ['GET /pets' => ['200:application/json' => ['truncated' => false, 'tests' => [$test]]]]]]];
        $test = ['class' => 'App\Tests\PetTest', 'method' => 'test_pets', 'dataProvider' => false];

        yield 'version 2' => [['version' => 2, 'specs' => []]];
        yield 'specs not a map' => [['version' => 1, 'specs' => 'api']];
        yield 'negative withoutTest' => [['version' => 1, 'specs' => ['api' => ['withoutTest' => -1, 'responses' => []]]]];
        yield 'tests not a list' => [['version' => 1, 'specs' => ['api' => ['withoutTest' => 0, 'responses' => ['GET /pets' => ['200:application/json' => ['truncated' => false, 'tests' => ['a' => $test]]]]]]]];
        yield 'tests empty' => [['version' => 1, 'specs' => ['api' => ['withoutTest' => 0, 'responses' => ['GET /pets' => ['200:application/json' => ['truncated' => false, 'tests' => []]]]]]]];
        yield 'response key without a colon' => [['version' => 1, 'specs' => ['api' => ['withoutTest' => 0, 'responses' => ['GET /pets' => ['200' => ['truncated' => false, 'tests' => [$test]]]]]]]];
        yield 'method with a data set suffix' => [$valid([...$test, 'method' => 'test_pets#0'])];
        yield 'method with a space' => [$valid([...$test, 'method' => 'test_pets with data set "x"'])];
        yield 'method with a semicolon' => [$valid([...$test, 'method' => 'test;rm'])];
        yield 'class with a shell substitution' => [$valid([...$test, 'class' => 'App\$(id)'])];
        yield 'class with a trailing separator' => [$valid([...$test, 'class' => 'App\\'])];
        yield 'dataProvider not a bool' => [$valid([...$test, 'dataProvider' => 1])];
    }

    #[Test]
    public function a_changed_403_finds_only_the_test_that_validated_it(): void
    {
        $this->validateAs('TraceTest', 'test_pet_allowed', '/pets', 200, ['id' => 1]);
        $this->validateAs('TraceTest', 'test_pet_denied', '/pets', 403, ['message' => 'no']);
        $this->validateAs('TraceTest', 'test_cats', '/cats', 200, ['id' => 2]);

        $this->assertSame([
            'GET /cats 200:application/json' => ['App\Tests\TraceTest::test_cats'],
            'GET /pets 200:application/json' => ['App\Tests\TraceTest::test_pet_allowed'],
            'GET /pets 403:application/json' => ['App\Tests\TraceTest::test_pet_denied'],
        ], self::index(TestIndexTracker::current()));
    }

    #[Test]
    public function two_tests_on_one_declaration_are_both_listed_and_a_repeat_is_listed_once(): void
    {
        $this->validateAs('BTest', 'test_b', '/pets', 200, ['id' => 1]);
        $this->validateAs('ATest', 'test_a', '/pets', 200, ['id' => 1]);
        $this->validateAs('ATest', 'test_a', '/pets', 200, ['id' => 2]);
        $this->validateAs('ATest', 'test_a', '/pets', 200, ['id' => 3]);

        $this->assertSame([
            'GET /pets 200:application/json' => ['App\Tests\ATest::test_a', 'App\Tests\BTest::test_b'],
        ], self::index(TestIndexTracker::current()));
    }

    #[Test]
    public function range_and_default_matches_index_the_selected_declaration(): void
    {
        $this->validateAs('RangeTest', 'test_ok', '/ranged', 200, ['id' => 1]);
        $this->validateAs('RangeTest', 'test_created', '/ranged', 201, ['id' => 1]);
        $this->validateAs('RangeTest', 'test_denied', '/ranged', 403, ['message' => 'no']);

        $this->assertSame([
            'GET /ranged 200:application/json' => ['App\Tests\RangeTest::test_ok'],
            'GET /ranged 2XX:application/json' => ['App\Tests\RangeTest::test_created'],
            'GET /ranged default:application/json' => ['App\Tests\RangeTest::test_denied'],
        ], self::index(TestIndexTracker::current()));
    }

    #[Test]
    public function an_observation_outside_a_test_is_counted_not_indexed(): void
    {
        $tracker = self::recordingTracker();
        $this->validate('/pets', 200, ['id' => 1]);
        $this->validate('/pets', 200, ['id' => 1]);

        $report = $tracker->reportOn(self::SPEC);
        $this->assertSame(2, $report['observationsWithoutTest']);
        $this->assertSame([], $report['entries']);
    }

    #[Test]
    public function a_finished_test_leaves_no_context_behind(): void
    {
        $tracker = self::recordingTracker();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);
        $tracker->leaveTest();
        $this->validate('/pets', 200, ['id' => 1]);

        $this->assertSame(1, $tracker->reportOn(self::SPEC)['observationsWithoutTest']);
    }

    #[Test]
    public function a_data_provider_test_is_listed_once_and_flagged(): void
    {
        $tracker = self::recordingTracker();
        foreach (range(1, 5) as $_) {
            $tracker->enterTest('App\Tests\ATest', 'test_a', true);
            $this->validate('/pets', 200, ['id' => 1]);
        }

        $this->assertSame(
            [['class' => 'App\Tests\ATest', 'method' => 'test_a', 'dataProvider' => true]],
            $tracker->reportOn(self::SPEC)['entries'][0]['tests'],
        );
    }

    #[Test]
    public function the_cap_keeps_the_first_tests_in_class_and_method_order(): void
    {
        $tracker = new TestIndexTracker();
        foreach (range(1, 21) as $i) {
            $tracker->enterTest(sprintf('App\Tests\T%02dTest', $i), 'test_x', false);
            $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');
        }

        $entry = $tracker->reportOn('api')['entries'][0];
        $this->assertTrue($entry['truncated']);
        $this->assertTrue($tracker->reportOn('api')['truncated']);
        $this->assertCount(TestIndexTracker::MAX_TESTS_PER_RESPONSE, $entry['tests']);
        $this->assertSame('App\Tests\T20Test', $entry['tests'][19]['class']);

        // A smaller identifier arriving later takes the place of the largest.
        $tracker->enterTest('App\Tests\T00Test', 'test_x', false);
        $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');
        $entry = $tracker->reportOn('api')['entries'][0];
        $this->assertSame('App\Tests\T00Test', $entry['tests'][0]['class']);
        $this->assertSame('App\Tests\T19Test', $entry['tests'][19]['class']);
    }

    #[Test]
    public function order_is_by_class_then_method(): void
    {
        $tracker = new TestIndexTracker();
        foreach ([['A\B', 'test_b'], ['A0', 'test_a'], ['A', 'test_z'], ['A', 'test_a']] as [$class, $method]) {
            $tracker->enterTest($class, $method, false);
            $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');
        }

        $this->assertSame(
            ['A::test_a', 'A::test_z', 'A0::test_a', 'A\B::test_b'],
            array_map(static fn(array $t): string => $t['class'] . '::' . $t['method'], $tracker->reportOn('api')['entries'][0]['tests']),
        );
    }

    #[Test]
    public function merging_worker_states_matches_one_run_in_either_order(): void
    {
        $tests = array_map(static fn(int $i): array => [sprintf('App\Tests\T%02dTest', $i), 'test_x'], range(1, 30));
        $single = new TestIndexTracker();
        $a = new TestIndexTracker();
        $b = new TestIndexTracker();
        foreach ($tests as $i => [$class, $method]) {
            foreach ([$single, $i % 2 === 0 ? $a : $b] as $tracker) {
                $tracker->enterTest($class, $method, $i === 3);
                $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');
                $tracker->recordOn('api', 'GET', '/cats', '200', 'application/json');
                $tracker->leaveTest();
                $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');
            }
        }

        $forward = new TestIndexTracker();
        $reversed = new TestIndexTracker();
        foreach ([$a, $b] as $worker) {
            $forward->importStateOn(self::wire($worker->exportStateOn()));
        }
        foreach ([$b, $a] as $worker) {
            $reversed->importStateOn(self::wire($worker->exportStateOn()));
        }

        $this->assertSame($single->reportOn('api'), $forward->reportOn('api'));
        $this->assertSame($single->reportOn('api'), $reversed->reportOn('api'));
        $this->assertSame(30, $forward->reportOn('api')['observationsWithoutTest']);
        $this->assertTrue($forward->reportOn('api')['entries'][0]['truncated']);
    }

    #[Test]
    public function a_union_past_the_cap_is_truncated_though_no_worker_was(): void
    {
        $a = new TestIndexTracker();
        $b = new TestIndexTracker();
        foreach (range(1, 22) as $i) {
            $worker = $i <= 11 ? $a : $b;
            $worker->enterTest(sprintf('App\Tests\T%02dTest', $i), 'test_x', false);
            $worker->recordOn('api', 'GET', '/pets', '200', 'application/json');
        }
        $this->assertFalse($a->reportOn('api')['truncated']);

        $a->importStateOn(self::wire($b->exportStateOn()));

        $this->assertTrue($a->reportOn('api')['truncated']);
        $this->assertCount(20, $a->reportOn('api')['entries'][0]['tests']);
    }

    #[Test]
    public function a_numeric_spec_name_round_trips_as_an_object(): void
    {
        $tracker = new TestIndexTracker();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);
        $tracker->recordOn('0', 'GET', '/pets', '200', '*');

        $json = json_encode($tracker->exportStateOn(), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"specs":{"0":', $json);

        $merged = new TestIndexTracker();
        $merged->importStateOn(self::wire($tracker->exportStateOn()));
        $this->assertSame($tracker->reportOn('0'), $merged->reportOn('0'));
    }

    /** @param array<string, mixed> $state */
    #[Test]
    #[DataProvider('provideA_malformed_state_is_rejected_before_any_of_it_appliesCases')]
    public function a_malformed_state_is_rejected_before_any_of_it_applies(array $state): void
    {
        $tracker = new TestIndexTracker();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);
        $tracker->recordOn('api', 'GET', '/pets', '200', 'application/json');
        $before = $tracker->reportOn('api');

        try {
            $tracker->importStateOn($state);
            $this->fail('expected the state to be rejected');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame($before, $tracker->reportOn('api'));
    }

    #[Test]
    public function a_skipped_or_unresolved_response_is_not_indexed_but_a_failing_one_is(): void
    {
        $tracker = self::recordingTracker();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);

        $skipping = new OpenApiResponseValidator(skipResponseCodes: ['5\d\d']);
        $this->assertTrue($skipping->validate(self::SPEC, 'GET', '/pets', 503, DecodedBody::present(null), 'application/json')->isSkipped());
        $this->assertNull($this->validate('/cats', 404, ['id' => 1])->matchedStatusCode());
        $this->assertFalse($this->validate('/pets', 200, ['id' => 'not an integer'])->isValid());

        $this->assertSame(['GET /pets 200:application/json' => ['App\Tests\ATest::test_a']], self::index($tracker));
        // Coverage itself still records the skipped and the unresolved response.
        $this->assertEqualsCanonicalizing(['GET /cats', 'GET /pets'], array_keys(OpenApiCoverageTracker::current()->getCoveredOn()[self::SPEC] ?? []));
    }

    /** A response without content is indexed under `*`; a media type the status does not declare is not indexed. */
    #[Test]
    public function an_undeclared_media_type_is_not_indexed_as_a_response_without_content(): void
    {
        $tracker = self::recordingTracker();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);

        $this->assertTrue((new OpenApiResponseValidator())->validate(self::SPEC, 'GET', '/empty', 204, DecodedBody::absent())->isValid());
        $undeclared = (new OpenApiResponseValidator())->validate(self::SPEC, 'GET', '/pets', 200, DecodedBody::present('x'), 'text/plain');
        $this->assertFalse($undeclared->isValid());
        $this->assertNull($undeclared->matchedContentType());

        $this->assertSame(['GET /empty 204:*' => ['App\Tests\ATest::test_a']], self::index($tracker));
    }

    #[Test]
    public function nothing_is_recorded_while_the_index_is_off(): void
    {
        $tracker = TestIndexTracker::current();
        $tracker->enterTest('App\Tests\ATest', 'test_a', false);
        $this->validate('/pets', 200, ['id' => 1]);

        $this->assertSame(['version' => 1, 'specs' => []], self::wire($tracker->exportStateOn()));
    }

    private static function recordingTracker(): TestIndexTracker
    {
        $tracker = TestIndexTracker::current();
        $tracker->setRecording(true);

        return $tracker;
    }

    /** @return array<string, list<string>> "METHOD path status:type" => "class::method" */
    private static function index(TestIndexTracker $tracker): array
    {
        $index = [];
        foreach ($tracker->reportOn(self::SPEC)['entries'] as $entry) {
            $index[$entry['endpoint'] . ' ' . $entry['statusKey'] . ':' . $entry['contentTypeKey']] = array_map(
                static fn(array $t): string => $t['class'] . '::' . $t['method'],
                $entry['tests'],
            );
        }

        return $index;
    }

    /**
     * Through JSON, as a sidecar travels.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    private static function wire(array $state): array
    {
        /** @var array<string, mixed> */
        return json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    private function validateAs(string $class, string $method, string $path, int $status, mixed $body): void
    {
        $tracker = self::recordingTracker();
        $tracker->enterTest('App\Tests\\' . $class, $method, false);
        $this->validate($path, $status, $body);
        $tracker->leaveTest();
    }

    private function validate(string $path, int $status, mixed $body): OpenApiValidationResult
    {
        return (new OpenApiResponseValidator())->validate(self::SPEC, 'GET', $path, $status, DecodedBody::present($body), 'application/json');
    }
}
