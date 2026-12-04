<?php declare(strict_types = 1);

namespace ScopeFeedSideEffects;

use ReflectionClass;

class Logger
{

	public function log(object $entry): void
	{
	}

}

/**
 * @extends ReflectionClass<object>
 */
final class Mirror extends ReflectionClass
{

}

/**
 * @param list<object> $list
 */
function sideEffects(
	object $printed,
	object $logged,
	Logger $logger,
	array $list,
	Mirror $mirror,
	object $stored,
	Mirror $reader,
	object $dumped
): void
{
	var_dump($printed);
	$logger->log($logged);
	usort($list, static fn (object $a, object $b): int => 0);
	$mirror->setStaticPropertyValue('p', $stored);
	$reader->getStaticProperties();
	print_r($dumped);
	dumpModifications($printed, $logged, $logger, $mirror, $stored, $reader, $dumped);
}
