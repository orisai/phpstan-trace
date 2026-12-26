<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Soundness;

use RuntimeException;

$traced = null;
sharedOuter();
mark('afterNested', $traced);
$traced = null;
sharedOuterOnSomePaths();
mark('afterNestedOnSomePaths', $traced);
$traced = null;
sharedGlobalsThenLocal();
mark('afterGlobalsThenLocal', $traced);
$traced = null;
sharedLocalThenGlobals();
$traced = null;
sharedRecursive(2);
mark('afterRecursive', $traced);
$traced = null;
try {
	sharedThrowing();
} catch (RuntimeException $e) {
	mark('thrown', $traced);
}

$traced = null;
SharedGlobalMethods::assign(new Traced());
mark('method', $traced);
$traced = null;
sharedAliased();
mark('aliased', $traced);
$traced = null;
sharedRebound();
mark('rebound', $traced);
$traced = new Traced();
sharedBoundOnSomePaths();
mark('afterBoundOnSomePaths', $traced);
$traced = null;
sharedAcrossRuns();
mark('afterRuns', $traced);
