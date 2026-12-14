<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * How surely a catch of a class takes an exception of a thrown class: the core compares names, a consumer's resolver is
 * given with Assumptions::withCatches(), the scope tier asks PHPStan's (PhpstanCatchResolver).
 */
interface CatchResolver
{

	/**
	 * @return int CERTAIN when every exception of the thrown class is of the caught class, NEVER when none can be, POSSIBLE
	 *     otherwise
	 */
	public function catches(ThrownClass $thrown, string $caught): int;

	/** What the answers depend on, part of the assumptions' digest. */
	public function fingerprint(): string;

}
