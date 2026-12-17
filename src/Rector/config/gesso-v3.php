<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Renaming\Rector\Name\RenameClassRector;
use Studio\Gesso\Rector\Rule\DecodedBodyArgumentRector;
use Studio\Gesso\Rector\Rule\EnumBindingExceptionForBindingToNewRector;
use Studio\Gesso\Rector\Rule\RemovedTraitHelperCallRector;
use Studio\Gesso\Rector\Rule\RemoveEnumBasePathArgumentRector;
use Studio\Gesso\Rector\Rule\RenamedAssertionRector;
use Studio\Gesso\Rector\Rule\RenamedPestExpectationRector;
use Studio\Gesso\Rector\Rule\StaticTrackerToCurrentInstanceRector;

// Gesso v2 → v3: the PHP renames and removals in UPGRADING.md
// ("From v2.9.x to v3.0.0"). Config keys and CLI flags are
// `gesso config:migrate`'s job, not this set's.
return static function (RectorConfig $rectorConfig): void {
    $rectorConfig->ruleWithConfiguration(RenameClassRector::class, [
        'Studio\Gesso\Fuzz\ContractCheck' => 'Studio\Gesso\Contract\ContractCheck',
        'Studio\Gesso\Fuzz\ContractCheckFailure' => 'Studio\Gesso\Contract\ContractCheckFailure',
        'Studio\Gesso\Fuzz\ContractCheckPlan' => 'Studio\Gesso\Contract\ContractCheckPlan',
        'Studio\Gesso\Fuzz\ContractCheckProbe' => 'Studio\Gesso\Contract\ContractCheckProbe',
        'Studio\Gesso\Fuzz\ContractCheckSkip' => 'Studio\Gesso\Contract\ContractCheckSkip',
        'Studio\Gesso\Fuzz\ContractCheckSummary' => 'Studio\Gesso\Contract\ContractCheckSummary',
        'Studio\Gesso\Fuzz\OpenApiContractChecks' => 'Studio\Gesso\Contract\OpenApiContractChecks',
    ]);

    $rectorConfig->rule(DecodedBodyArgumentRector::class);
    $rectorConfig->rule(EnumBindingExceptionForBindingToNewRector::class);
    // StaticTrackerToCurrentInstanceRector prints what it leaves for manual
    // migration. Keep it silent when stdout carries a machine-readable report.
    // Only the main process knows: Rector starts every worker with
    // `--output-format json`, and the worker inherits the variable.
    $arguments = $_SERVER['argv'] ?? [];
    if (($arguments[1] ?? null) !== 'worker') {
        \putenv('GESSO_RECTOR_SILENT=' . \preg_match('/--output-format[= ](?!console)/', \implode(' ', $arguments)));
    }
    $rectorConfig->rule(StaticTrackerToCurrentInstanceRector::class);
    $rectorConfig->rule(RemoveEnumBasePathArgumentRector::class);
    $rectorConfig->rule(RemovedTraitHelperCallRector::class);
    $rectorConfig->rule(RenamedAssertionRector::class);
    $rectorConfig->rule(RenamedPestExpectationRector::class);
};
