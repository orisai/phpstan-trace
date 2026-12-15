<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Own;

use function OriPhpstan\Trace\Testing\dumpTrace;

$qb = new QueryBuilder();
goto end;
$qb->select('skipped');
end:
dumpTrace($qb);
