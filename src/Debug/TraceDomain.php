<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Debug;

use OriPhpstan\Trace\Compose\DomainState;
use PHPStan\Analyser\Scope;

/**
 * A domain whose own trace a dumpTrace() call reads in place of a neutral one: the dump then shows the bodies that trace
 * entered, the models and tags that answered, and where and why the domain's answer opened.
 */
interface TraceDomain
{

	/** The trace as the dump names it, e.g. `the forms trace`. */
	public function getName(): string;

	/**
	 * Runs the domain's trace of the body holding the dump as the domain runs it for its answers, with the dump attached
	 * (DumpedTrace::attach(), DumpedTrace::paths()).
	 *
	 * @param list<string> $classes the classes of the dumped value
	 * @return bool false when the domain does not trace values of the classes or runs no trace of the body
	 */
	public function traceForDump(array $classes, Scope $scope, DumpedTrace $trace): bool;

	/**
	 * Why the domain's answer for each object it follows on a path is open.
	 *
	 * @return array<string, list<string>> the reasons by object id
	 */
	public function openReasons(DomainState $state): array;

}
