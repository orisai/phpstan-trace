<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

// How surely a catch of a class takes an exception of another (or of a subclass of it): CERTAIN when every such
// exception is of the caught class, NEVER when none can be, POSSIBLE otherwise. The core compares names only (the same
// class or Throwable: CERTAIN, anything else POSSIBLE); a consumer knowing the classes says more, given with
// Assumptions::withCatches(); the scope tier asks PHPStan's (PhpstanCatchResolver). The fingerprint names what the
// answers depend on and is part of the assumptions' digest.
interface CatchResolver
{

	public function catches(string $thrown, string $caught): int;

	public function fingerprint(): string;

}
