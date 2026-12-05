<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\ScopeFeed\Thrown;

use DomainException;
use LogicException;
use RuntimeException;

interface Marker
{

}

class Base extends LogicException
{

}

final class Sealed extends RuntimeException
{

}

function narrowerCatch(object $form): void
{
	try {
		$copy = clone $form;
	} catch (DomainException $e) {
		echo 'caught';
	}
}

function narrowerCatchOrSubclass(object $form): void
{
	try {
		$copy = clone $form;
	} catch (DomainException $e) {
		echo 'caught';
	}
}

function widerCatch(object $form): void
{
	try {
		$copy = clone $form;
	} catch (LogicException $e) {
		echo 'caught';
	}
}

function widerCatchOrSubclass(object $form): void
{
	try {
		$copy = clone $form;
	} catch (LogicException $e) {
		echo 'caught';
	}
}

function interfacePastAFinalClass(object $form): void
{
	try {
		$copy = clone $form;
	} catch (Sealed $e) {
		echo 'caught';
	}
}

function interfaceUnderAClass(object $form): void
{
	try {
		$copy = clone $form;
	} catch (RuntimeException $e) {
		echo 'caught';
	}
}

function unionAllCaught(object $form): void
{
	try {
		$copy = clone $form;
	} catch (RuntimeException $e) {
		echo 'caught';
	} catch (LogicException $e) {
		echo 'caught';
	}
}

function unionPartlyCaught(object $form): void
{
	try {
		$copy = clone $form;
	} catch (RuntimeException $e) {
		echo 'caught';
	}
}
