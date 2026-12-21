<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Baseline;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\BaselineGrowth;
use Studio\Gesso\Baseline\CoverageBaseline;
use Studio\Gesso\Baseline\CoverageBaselineEntry;
use Studio\Gesso\Baseline\CoverageBaselineFile;
use Studio\Gesso\Baseline\EnumBindingBaselineFile;
use Studio\Gesso\Baseline\RuleBaselineFile;
use Studio\Gesso\Baseline\ViolationBaseline;
use Studio\Gesso\Baseline\ViolationBaselineFile;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Internal\AgentEnvironment;

use function file_put_contents;
use function is_dir;
use function mkdir;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

class BaselineGrowthTest extends TestCase
{
    private string $tmpDir = '';
    private string $path = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/gesso-growth-' . uniqid('', true);
        mkdir($this->tmpDir, 0o755, recursive: true);
        $this->path = $this->tmpDir . '/baseline.json';
        AgentEnvironment::assume(true);
    }

    protected function tearDown(): void
    {
        AgentEnvironment::assume(false);
        @unlink($this->path);
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    #[Test]
    public function without_an_agent_there_is_no_warning_and_no_file_is_read(): void
    {
        AgentEnvironment::assume(false);
        // A malformed file would change the warning if it were read.
        file_put_contents($this->path, 'not json');

        $this->assertNull(BaselineGrowth::agentWarning($this->path, self::violations('a')));
        $this->assertNull(BaselineGrowth::agentEnumWarning($this->path, ['App\\A' => '#/components/schemas/A']));
    }

    #[Test]
    public function it_names_only_the_entries_the_previous_file_lacked(): void
    {
        ViolationBaselineFile::write($this->path, self::violations('a'));

        $this->assertSame(
            "[Gesso] WARNING: a coding agent regenerated the violation baseline {$this->path}: 1 entry added (1 -> 2 entries, 0 removed).\n"
            . "  Each added entry turns a failing contract check into a known violation:\n"
            . "  + [s] GET /b status=200 response.body\n"
            . "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n",
            BaselineGrowth::agentWarning($this->path, self::violations('a', 'b')),
        );
    }

    #[Test]
    public function an_identical_regeneration_still_warns(): void
    {
        ViolationBaselineFile::write($this->path, self::violations('a'));

        $this->assertSame(
            "[Gesso] WARNING: a coding agent regenerated the violation baseline {$this->path}: no entries added (1 -> 1 entries, 0 removed).\n"
            . "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n",
            BaselineGrowth::agentWarning($this->path, self::violations('a')),
        );
    }

    #[Test]
    public function a_removal_only_regeneration_lists_nothing(): void
    {
        ViolationBaselineFile::write($this->path, self::violations('a', 'b'));

        $warning = (string) BaselineGrowth::agentWarning($this->path, self::violations('a'));

        $this->assertStringContainsString(': no entries added (2 -> 1 entries, 1 removed).', $warning);
        $this->assertStringNotContainsString('  + ', $warning);
    }

    #[Test]
    public function a_same_count_replacement_names_the_new_entry(): void
    {
        ViolationBaselineFile::write($this->path, self::violations('a'));

        $warning = (string) BaselineGrowth::agentWarning($this->path, self::violations('b'));

        $this->assertStringContainsString(': 1 entry added (1 -> 1 entries, 1 removed).', $warning);
        $this->assertStringContainsString('  + [s] GET /b ', $warning);
        $this->assertStringNotContainsString('GET /a', $warning);
    }

    #[Test]
    public function a_missing_previous_file_counts_every_entry_as_added(): void
    {
        $warning = (string) BaselineGrowth::agentWarning($this->path, self::violations('a', 'b'));

        $this->assertStringContainsString(': 2 entries added (no previous file, 0 -> 2 entries).', $warning);
        $this->assertStringContainsString("  + [s] GET /a status=200 response.body\n  + [s] GET /b status=200 response.body\n", $warning);
    }

    #[Test]
    public function a_malformed_previous_file_does_not_claim_every_entry_was_added(): void
    {
        file_put_contents($this->path, '{"baseline_version": 99, "violations": []}');

        $this->assertSame(
            "[Gesso] WARNING: a coding agent regenerated the violation baseline {$this->path}: the previous file could not be read, so the comparison is unavailable; 2 entries written.\n"
            . "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n",
            BaselineGrowth::agentWarning($this->path, self::violations('a', 'b')),
        );
    }

    #[Test]
    public function an_existing_path_that_is_not_a_regular_file_is_not_read(): void
    {
        mkdir($this->path);

        try {
            $this->assertStringContainsString(
                ': the previous file could not be read, so the comparison is unavailable; 1 entry written.',
                (string) BaselineGrowth::agentWarning($this->path, self::violations('a')),
            );
            $this->assertStringContainsString(
                ': the previous file could not be read, so the comparison is unavailable; 1 binding written.',
                (string) BaselineGrowth::agentEnumWarning($this->path, ['App\\A' => '#/components/schemas/A']),
            );
        } finally {
            rmdir($this->path);
        }
    }

    #[Test]
    public function the_listing_is_sorted_and_capped_at_twenty(): void
    {
        $names = [];
        for ($i = 22; $i >= 1; $i--) {
            $names[] = sprintf('p%02d', $i);
        }

        $warning = (string) BaselineGrowth::agentWarning($this->path, self::violations(...$names));

        $this->assertStringContainsString("  + [s] GET /p01 status=200 response.body\n", $warning);
        $this->assertStringContainsString("  + [s] GET /p20 status=200 response.body\n  … and 2 more; see {$this->path} for the full list.\n", $warning);
        $this->assertStringNotContainsString('/p21', $warning);
        $this->assertStringNotContainsString('/p22', $warning);
    }

    #[Test]
    public function control_characters_in_entry_fields_cannot_forge_log_lines(): void
    {
        $baseline = new ViolationBaseline();
        $baseline->add(new ViolationFingerprint('s', 'GET', "/x\n::error::forged\e[31m", '200', null, 'response.body', null, null));

        $warning = (string) BaselineGrowth::agentWarning($this->path, $baseline);

        $this->assertStringContainsString('  + [s] GET /x?::error::forged?[31m status=200', $warning);
        $this->assertStringNotContainsString("\n::error::", $warning);
    }

    #[Test]
    public function the_coverage_variant_explains_what_an_added_entry_hides(): void
    {
        $before = new CoverageBaseline();
        $before->add(CoverageBaselineEntry::create('s', 'GET', '/a', '200', 'application/json'));
        CoverageBaselineFile::write($this->path, $before);
        $after = new CoverageBaseline();
        $after->add(CoverageBaselineEntry::create('s', 'GET', '/a', '200', 'application/json'));
        $after->add(CoverageBaselineEntry::create('s', 'GET', '/a', '404', 'application/json'));

        $this->assertSame(
            "[Gesso] WARNING: a coding agent regenerated the coverage baseline {$this->path}: 1 entry added (1 -> 2 entries, 0 removed).\n"
            . "  Each added entry lets a declared response stay untested:\n"
            . "  + [s] GET /a status=404 content-type=application/json\n"
            . "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n",
            BaselineGrowth::agentWarning($this->path, $after),
        );
    }

    #[Test]
    public function a_violation_file_where_a_coverage_baseline_is_written_is_unreadable_as_the_previous_one(): void
    {
        ViolationBaselineFile::write($this->path, self::violations('a'));

        $this->assertStringContainsString(
            'the previous file could not be read',
            (string) BaselineGrowth::agentWarning($this->path, new CoverageBaseline()),
        );
    }

    #[Test]
    public function the_enum_variant_labels_removed_re_pointed_and_added_bindings(): void
    {
        EnumBindingBaselineFile::write($this->path, [
            'App\\Kept' => '#/components/schemas/Kept',
            'App\\Moved' => '#/components/schemas/Old',
            'App\\Gone' => '#/components/schemas/Gone',
        ]);

        $this->assertSame(
            "[Gesso] WARNING: a coding agent regenerated the enum binding baseline {$this->path}: 1 removed, 1 re-pointed, 1 added (3 -> 3 bindings).\n"
            . "  GSO408 no longer reports a removed or re-pointed binding, nor GSO409 an added one:\n"
            . "  - App\\Gone (was #/components/schemas/Gone)\n"
            . "  ~ App\\Moved: #/components/schemas/Old -> #/components/schemas/New\n"
            . "  + App\\New -> #/components/schemas/Fresh\n"
            . "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n",
            BaselineGrowth::agentEnumWarning($this->path, [
                'App\\Kept' => '#/components/schemas/Kept',
                'App\\Moved' => '#/components/schemas/New',
                'App\\New' => '#/components/schemas/Fresh',
            ]),
        );
    }

    #[Test]
    public function an_unchanged_enum_regeneration_still_warns(): void
    {
        EnumBindingBaselineFile::write($this->path, ['App\\A' => '#/components/schemas/A']);

        $this->assertSame(
            "[Gesso] WARNING: a coding agent regenerated the enum binding baseline {$this->path}: no bindings changed (1 -> 1 bindings).\n"
            . "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n",
            BaselineGrowth::agentEnumWarning($this->path, ['App\\A' => '#/components/schemas/A']),
        );
    }

    #[Test]
    public function the_enum_variant_handles_a_missing_and_a_malformed_previous_file(): void
    {
        $this->assertStringContainsString(
            ': 1 added (no previous file, 0 -> 1 bindings).',
            (string) BaselineGrowth::agentEnumWarning($this->path, ['App\\A' => '#/components/schemas/A']),
        );

        file_put_contents($this->path, 'not json');
        $this->assertStringContainsString(
            ': the previous file could not be read, so the comparison is unavailable; 1 binding written.',
            (string) BaselineGrowth::agentEnumWarning($this->path, ['App\\A' => '#/components/schemas/A']),
        );
    }

    #[Test]
    public function the_rule_variant_names_the_added_mismatches(): void
    {
        $entry = static fn(string $field): array => ['spec' => 's', 'method' => 'POST', 'openapi_path' => '/a', 'location' => 'body', 'field' => $field, 'keyword' => 'max'];
        $this->assertStringContainsString(
            ': 1 entry added (no previous file, 0 -> 1 entries).',
            (string) BaselineGrowth::agentRuleWarning($this->path, RuleBaselineFile::index([$entry('a')])),
        );

        RuleBaselineFile::write($this->path, [$entry('a'), $entry('old')]);
        $this->assertSame(
            "[Gesso] WARNING: a coding agent regenerated the rule baseline {$this->path}: 1 entry added (2 -> 2 entries, 1 removed).\n"
            . "  Each added entry accepts a rule and a schema that disagree:\n"
            . "  + [s] POST /a body b keyword=max\n"
            . "  Fix the cause instead of regenerating the baseline, unless a maintainer approved this change.\n",
            BaselineGrowth::agentRuleWarning($this->path, RuleBaselineFile::index([$entry('a'), $entry('b')])),
        );

        file_put_contents($this->path, 'not json');
        $this->assertStringContainsString('could not be read', (string) BaselineGrowth::agentRuleWarning($this->path, []));
    }

    private static function violations(string ...$paths): ViolationBaseline
    {
        $baseline = new ViolationBaseline();
        foreach ($paths as $path) {
            $baseline->add(new ViolationFingerprint('s', 'GET', '/' . $path, '200', null, 'response.body', null, null));
        }

        return $baseline;
    }
}
