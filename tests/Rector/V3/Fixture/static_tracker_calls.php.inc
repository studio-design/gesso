<?php

use Studio\Gesso\Coverage\OpenApiCoverageTracker;

if (OpenApiCoverageTracker::hasAnyCoverage('front')) {
    OpenApiCoverageTracker::current()->hasAnyCoverageOn('back');
}

OpenApiCoverageTracker::recordRequest('front', 'GET', '/v1/pets');
OpenApiCoverageTracker::recordRequest(path: '/v1/pets', specName: 'front', method: 'GET');
OpenApiCoverageTracker::recordResponse(...$observation);
OpenApiCoverageTracker::recordResponse(
    'front',
    'GET',
    '/v1/pets',
    statusKey: '200',
    contentTypeKey: null,
    schemaValidated: true,
);
$covered = OpenApiCoverageTracker::getCovered()['front'] ?? [];
$coverage = \Studio\Gesso\Coverage\OpenApiCoverageTracker::computeCoverage('front');

?>
-----
<?php

use Studio\Gesso\Coverage\OpenApiCoverageTracker;

if (OpenApiCoverageTracker::current()->hasAnyCoverageOn('front')) {
    OpenApiCoverageTracker::current()->hasAnyCoverageOn('back');
}

OpenApiCoverageTracker::current()->recordRequestOn('front', 'GET', '/v1/pets');
OpenApiCoverageTracker::current()->recordRequestOn(path: '/v1/pets', specName: 'front', method: 'GET');
OpenApiCoverageTracker::current()->recordResponseOn(...$observation);
OpenApiCoverageTracker::current()->recordResponseOn('front', 'GET', '/v1/pets', statusKey: '200', contentTypeKey: null, schemaValidated: true);
$covered = OpenApiCoverageTracker::current()->getCoveredOn()['front'] ?? [];
$coverage = \Studio\Gesso\Coverage\OpenApiCoverageTracker::current()->computeCoverageOn('front');

?>
