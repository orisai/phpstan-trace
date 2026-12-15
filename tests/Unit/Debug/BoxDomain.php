<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Debug;

use OriPhpstan\Trace\Compose\Composer;
use OriPhpstan\Trace\Compose\DomainState;
use OriPhpstan\Trace\Compose\PathState;
use OriPhpstan\Trace\Debug\DumpedTrace;
use OriPhpstan\Trace\Debug\TraceDomain;
use OriPhpstan\Trace\Dispatch\CallResolver;
use OriPhpstan\Trace\Summary\MethodSummaries;
use OriPhpstan\Trace\VendorBoundary;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use Tests\OriPhpstan\Trace\Unit\Debug\Fixtures\Vendor\Box;
use function assert;
use function in_array;

final class BoxDomain implements TraceDomain
{

	private ReflectionProvider $reflectionProvider;

	private MethodSummaries $summaries;

	private VendorBoundary $boundary;

	public function __construct(
		ReflectionProvider $reflectionProvider,
		MethodSummaries $summaries,
		VendorBoundary $boundary
	)
	{
		$this->reflectionProvider = $reflectionProvider;
		$this->summaries = $summaries;
		$this->boundary = $boundary;
	}

	public function getName(): string
	{
		return 'the box trace';
	}

	public function traceForDump(array $classes, Scope $scope, DumpedTrace $trace): bool
	{
		$function = $scope->getFunction();
		if (!in_array(Box::class, $classes, true) || $function === null || !$scope->isInClass()) {
			return false;
		}

		$class = $scope->getClassReflection();
		$hooks = new BoxHooks();
		$composer = new Composer(
			$this->reflectionProvider,
			$this->summaries,
			new CallResolver(),
			$this->boundary,
			$hooks,
			$class,
		);
		$trace->attach($composer, $hooks);
		$composer->invoke(
			$class->getNativeReflection()->getMethod($function->getName()),
			$trace->paths([new PathState([], new BoxState())]),
		);

		return true;
	}

	public function openReasons(DomainState $state): array
	{
		assert($state instanceof BoxState);

		return $state->getOpen();
	}

}
