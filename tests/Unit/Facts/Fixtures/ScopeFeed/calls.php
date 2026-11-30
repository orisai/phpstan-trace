<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts\Fixtures\ScopeFeed;

/**
 * @param-out int $out
 */
function promised(?int &$out): void
{
	$out = 1;
}

function unpromised(?int &$out): void
{
}

function byValue(?int $in): void
{
}

/**
 * @return never
 */
function stop()
{
	throw new \Exception();
}

class Holder
{

	public function __construct(?int &$out = null)
	{
	}

	public function method(?int &$out): void
	{
	}

	public static function staticMethod(?int &$out): void
	{
	}

	public function byValue(?int $in): void
	{
	}

}

function withOutType(string $s): void
{
	preg_match('~a~', $s, $m);
	echo $m;
}

function withoutOutType(): void
{
	getimagesize('x', $info);
	echo $info;
}

function userFunctions(): void
{
	promised($p);
	unpromised($q);
	$r = 1;
	byValue($r);
	echo $p, $q, $r;
}

function methods(Holder $h, int $c): void
{
	$h->method($a);
	Holder::staticMethod($b);
	new Holder($c);
	$d = 1;
	$h->byValue($d);
	echo $a, $b, $c, $d;
}

function neverEndsAPath(bool $c): void
{
	$x = 1;
	if ($c) {
		$x = 2;
		stop();
	}

	echo $x;
}

function unresolved($o): void
{
	$o->unknown($v);
	echo $v;
}

function noParameters(): void
{
}

function extraArgument(): void
{
	$e = 1;
	noParameters($e);
	echo $e;
}

/**
 * @param list<int> $s
 */
function modelled(array $s, string $t): void
{
	sort($s);
	end($s);
	array_push($s, 1);
	settype($t, 'int');
	echo $s;
}
