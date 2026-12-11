<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App;

eval('namespace Tests\OriPhpstan\Trace\Unit\Hierarchy\Fixtures\Finality\App; final class Evaluated extends Plain { public function helper(): void {} }');

class_alias(Plain::class, $alias);
