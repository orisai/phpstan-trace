<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Summary\Fixtures\OneLine;

final class First { public function run(): int { return 1; } } final class Second { public function RUN(): int { return 2; } }

trait Shared { public function run(): int { return 3; } } final class UsesShared { use Shared; } final class AlsoUsesShared { use Shared; } final class Other { public function run(): int { return 4; } }

enum Suit { case Hearts; public function run(): int { return 5; } } final class BesideEnum { public function run(): int { return 6; } }

final class Named { public function run(): int { return 7; } } $anonymous = new class { public function run(): int { return 8; } };

$first = new class { public function run(): int { return 9; } }; $second = new class { public function run(): int { return 10; } };

final class Hooked { public int $value { get => 11; } } final class HookedToo { public int $value { get => 12; } }
