<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

$traced = new Traced();
globalMarked();
globalsMarked();
globalUnset();
mark('kept', $traced);
globalReplaced();
mark('replaced', $traced);
$traced = new Traced();
globalsReplaced();
mark('replacedThroughGlobals', $traced);
$traced = null;
globalAssigned();
mark('assigned', $traced);
