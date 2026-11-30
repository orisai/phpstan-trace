<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures\Facts;

use Exception;

final class Constructs
{

	public $q;

	public function assign($b)
	{
		$a = $b;
	}

	public function operator()
	{
		$a .= 'x';
		$c += 1;
	}

	public function coalesceAssign($b)
	{
		$a ??= $b;
		$o['k'] ??= 1;
	}

	public function offsetWrite($e)
	{
		$a['k'] = $e;
	}

	public function propertyWrite($o, $e)
	{
		$o->p = $e;
		$this->q = $e;
	}

	public function destructuring($e, $i)
	{
		[$a, 'k' => $b] = $e;
		[$rows[$i]] = [1];
	}

	public function foreachVariables($x)
	{
		foreach ($x as $k => $v) {
		}
		foreach ($x as &$r) {
		}
		foreach ($x as [$p, $q]) {
		}
	}

	public function caught()
	{
		try {
			$this->run();
		} catch (Exception $e) {
		}
	}

	public function staticAndGlobal()
	{
		static $s = 1;
		global $g;
	}

	public function reference($b, $d)
	{
		$a = &$b;
		$c = [&$d];
	}

	public function increment($c)
	{
		$a++;
		--$b;
		$c['k']++;
	}

	public function unsetVariable($a)
	{
		unset($a);
	}

	public function unsetPlace($a, $o)
	{
		unset($a['k'], $o->p);
	}

	public function byReferenceArgument($a, $b, $c, $d, $e)
	{
		f($a);
		$this->m($b);
		self::s($c);
		new self($d);
		f($e['k']);
	}

	public function closureUse($x)
	{
		return function () use ($x) {
			return $x;
		};
	}

	public function closureUseByReference($x)
	{
		return function () use (&$x) {
			$x = 1;
		};
	}

	public function arrowFunction($x)
	{
		return fn ($p) => $x + $p + $this->q;
	}

	public function scopeByName($a, $n, $s)
	{
		extract($a);
		$$n = 1;
		eval('return 1;');
		compact('a');
		get_defined_vars();
		parse_str($s);
		parse_str($s, $out);
	}

	public function included()
	{
		include __DIR__ . '/x.php';
	}

	public function guarded($e)
	{
		isset($a, $b['k']);
		empty($c);
		$d ?? $e;
	}

	public function parameters($a, &$b, ...$c)
	{
	}

}
