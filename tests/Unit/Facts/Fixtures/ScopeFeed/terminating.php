<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\ScopeFeed;

use LogicException;
use RuntimeException;

class NotImplementedException extends LogicException
{

}

function clonedInATry(object $form): void
{
	$x = 1;
	try {
		$x = 2;
		$copy = clone $form;
	} catch (RuntimeException $e) {
		echo $x;
	} catch (LogicException $e) {
		echo $x;
	}

	echo $x;
}

function clonedPastTheCatch(object $form): void
{
	try {
		$copy = clone $form;
	} catch (RuntimeException $e) {
		echo 'caught';
	}

	echo 'after';
}
