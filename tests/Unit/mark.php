<?php declare(strict_types = 1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Squiz.PHP.InnerFunctions, Squiz.WhiteSpace.FunctionSpacing -- an inner function has no body a trace finds

// @phpstan-ignore expr.resultUnused (it declares the function)
(static function (): void {
	/**
	 * Records the objects the value may be where a fixture calls it (TracedValueHooks::leaf()); declared where a trace
	 * finds no body to enter.
	 *
	 * @param mixed $value
	 */
	function mark(string $name, $value = null): void
	{
		// The domain of the test reads the call.
	}
})();
