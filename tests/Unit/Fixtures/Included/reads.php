<?php declare(strict_types = 1);

$kept->foo = 1;
$kept->items[] = 2;
$copy = $kept;
is_object($kept);
is_object($kept->foo);
is_object($kept['x']);
\Tests\OriPhpstan\Trace\Unit\Fixtures\Outside\ComposerOutside::kept($kept);
