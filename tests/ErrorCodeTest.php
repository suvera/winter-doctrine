<?php

declare(strict_types=1);

// winter-boot 2.4+ error codes: DoctrineError is a valid catalog in the
// reserved DOCTR area, and the uncoded throw sites of src/ match
// tests/uncoded-baseline.txt, which may only shrink (empty before the 2.4
// tag). WB_UPDATE_ERROR_BASELINE=1 regenerates the baseline.
// Run with: php tests/run.php

use dev\winterframework\doctrine\error\DoctrineError;
use dev\winterframework\exception\code\ErrorCodeCatalog;
use dev\winterframework\test\error\ErrorCodeAssert;
use WinterDoctrineTest\Support\Checks;

require_once __DIR__ . '/bootstrap.php';

$src = dirname(__DIR__) . '/src';
$baseline = __DIR__ . '/uncoded-baseline.txt';
if (getenv('WB_UPDATE_ERROR_BASELINE') === '1') {
    file_put_contents($baseline, "# Error-code ratchet: may only shrink; empty before the 2.4 tag.\n"
        . ErrorCodeAssert::generateBaseline($src));
}

Checks::check('DoctrineError is a valid catalog in DOCTR',
    ErrorCodeAssert::catalogProblems([DoctrineError::class], ['DOCTR']) === []);

$cat = new ErrorCodeCatalog();
$cat->register(DoctrineError::class, ['DOCTR']);
Checks::check('DoctrineError registers alongside the core codes', $cat->get('WINTER-DOCTR-0000') === DoctrineError::UNCLASSIFIED);

$problems = ErrorCodeAssert::scanThrowSites($src, [], $baseline);
foreach ($problems as $p) {
    echo '  ' . $p . "\n";
}
Checks::check('uncoded throw sites only shrink', $problems === []);
