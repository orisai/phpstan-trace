<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Fixtures;

use Closure;
use Exception;
use stdClass;
use Tests\OriPhpstan\Trace\Unit\Fixtures\Outside\ComposerOutside;
use Throwable;

abstract class ComposerBase
{

	/** @var list<int> */
	public array $items = [];

	public bool $flag = false;

	public ?object $kept = null;

	public const KNOWN = [];

	public const VARIANTS = [];

	public const DUPLICATED = [];

	public const PAIRS = [];

	public function branches(): void
	{
		if ($this->flag) {
			mark('inIf');
		} elseif (true) {
			mark('inElseif');
		} else {
			mark('neverElse');
		}

		if (false) {
			mark('neverIf');
		}

		mark('after');
	}

	public function operands(): void
	{
		$this->flag && $this->helper();
		$this->flag ? $this->other() : null;
	}

	public function exits(): void
	{
		if ($this->flag) {
			return;
		}

		mark('afterReturn');
		if (!$this->flag) {
			throw new Exception();
		}

		mark('afterThrow');
	}

	public function denials(): void
	{
		if ($this->flag) {
			$this->deny();
		}

		mark('afterDeny');
	}

	public function loops(): void
	{
		foreach ($this->items as $item) {
			mark('inLoop');
			if ($item > 1) {
				break;
			}
		}

		do {
			mark('inDo');
		} while ($this->flag);
	}

	public function tries(): void
	{
		try {
			mark('inTry');
		} catch (Throwable $e) {
			mark('inCatch');
		} finally {
			mark('inFinally');
		}
	}

	public function switches(int $x): void
	{
		switch ($x) {
			case 1:
				mark('one');
				// falls through
			case 2:
				mark('two');

				break;
			default:
				mark('other');
		}
	}

	public function functions(int $value): void
	{
		composerRecursive($value);
		composerGenerator($value);
		composerJumps($value);
		if ($this->flag) {
			composerNever($value);
		}

		composerDeep($value);
	}

	public function modelledByFile(int $value): void
	{
		ComposerModelled::run($value);
	}

	public function oneLine(int $value): void
	{
		ComposerOneLineToo::run($value);
		composerOneLineToo($value);
	}

	public function recursion(): void
	{
		$this->recursion();
		$this->hook();
		self::lexical();
		mark('recursed');
	}

	abstract protected function hook(): void;

	protected function deny(): void
	{
		mark('denied');
	}

	protected function helper(): void
	{
		mark('helped');
	}

	protected function other(): void
	{
		mark('otherHelped');
	}

	protected static function lexical(): void
	{
		mark('baseLexical');
	}

	/**
	 * @param mixed $traced
	 * @param mixed $unknown
	 */
	public function opaque($traced, $unknown, callable $callback, string $plain): void
	{
		$unknown->call($traced);
		$callback($traced);
		$unknown->call($plain);
		ComposerOutside::followed($traced);
		ComposerOutside::modelled($traced);
		ComposerOutside::followed($plain);
		$this->byReference($traced);
		$this->collected($traced);
		Closure::fromCallable($traced);
		ComposerOutside::chain1($traced);
		$unknown->later(static function (): void {
			mark('inCallback');
		});
	}

	public function pastTheParametersIgnored(object $traced): void
	{
		$this->declaresNone($traced);
	}

	public function pastTheParametersRead(object $traced): void
	{
		$this->readsWhatItIsPassed($traced);
	}

	public function pastTheParametersReadOneByOne(object $traced): void
	{
		$this->readsOneOfWhatItIsPassed($traced);
	}

	public function pastTheParametersOfAClosure(object $traced): void
	{
		$handler = static function (): void {
			mark('handler');
		};
		$handler($traced);
	}

	private function declaresNone(): void
	{
		mark('declaresNone');
	}

	private function readsWhatItIsPassed(): void
	{
		mark('readsWhatItIsPassed', func_get_args());
	}

	private function readsOneOfWhatItIsPassed(): void
	{
		mark('readsOneOfWhatItIsPassed', func_get_arg(0));
	}

	/**
	 * @param mixed ...$values
	 */
	private function collected(...$values): void
	{
	}

	/**
	 * @param mixed $value
	 */
	private function byReference(&$value): void
	{
		mark('byReferenceEntered');
	}

	/**
	 * @param list<int> $items
	 */
	public function values(array $items): void
	{
		$made = new stdClass();
		$alias = $made;
		mark('alias', $alias);
		mark('returned', $this->give($alias));
		$replaced = $made;
		$replaced = 1;
		mark('replaced', $replaced);
		$carried = null;
		foreach ($items as $item) {
			mark('carried', $carried);
			$carried = $made;
		}
	}

	private function give(object $value): object
	{
		return $value;
	}

	/**
	 * @param array<string, mixed> $vars
	 * @param list<object> $others
	 */
	public function rewrittenLocals(array $vars, array $others, string $name): void
	{
		$caught = new ComposerProduct();
		try {
			$this->elsewhere();
		} catch (Exception $caught) {
		}

		mark('caught', $caught);
		$outer = new ComposerProduct();
		$closure = function (): void {
			$outer = new stdClass();
		};
		$closure();
		mark('closureLocal', $outer);
		$arrow = fn () => $outer = new stdClass();
		$arrow();
		mark('arrowLocal', $outer);
		$extracted = new ComposerProduct();
		extract($vars + [$this->product()]);
		mark('extracted', $extracted);
		$included = new ComposerProduct();
		include __DIR__ . '/nowhere.php';
		mark('included', $included);
		$evaluated = new ComposerProduct();
		eval('');
		mark('evaluated', $evaluated);
		$variableVariable = new ComposerProduct();
		$$name = 1;
		mark('variableVariable', $variableVariable);
		$named = new ComposerProduct();
		compact('named');
		mark('named', $named);
		$looped = new ComposerProduct();
		foreach ($others as $looped) {
		}

		mark('looped', $looped);
		$modified = new ComposerProduct();
		$modified->foo = 1;
		mark('modified', $modified);
		$referenced = new ComposerProduct();
		$alias = &$referenced;
		$alias = new stdClass();
		mark('referenced', $referenced);
		$passed = new ComposerProduct();
		$this->replace($passed);
		mark('passed', $passed);
		$passedOut = new ComposerProduct();
		ComposerOutside::replace($passedOut);
		mark('passedOut', $passedOut);
		$keptOut = new ComposerProduct();
		ComposerOutside::kept($keptOut);
		$viaClosure = new ComposerProduct();
		$partial = ComposerOutside::replace(...);
		$partial($viaClosure);
		mark('viaClosure', $viaClosure);
		mark('keptOut', $keptOut);
		$typed = new ComposerProduct();
		settype($typed, 'array');
		mark('typed', $typed);
		$counted = new ComposerProduct();
		is_object($counted);
		mark('counted', $counted);
	}

	/**
	 * @param mixed $service
	 * @param class-string $class
	 */
	public function passedToUnknownCallees($service, string $function, string $method, string $class): void
	{
		$receiver = new ComposerProduct();
		$service->run($receiver);
		mark('receiver', $receiver);
		$named = new ComposerProduct();
		$service->run(value: $named);
		mark('named', $named);
		$dynamic = new ComposerProduct();
		$function($dynamic);
		mark('dynamic', $dynamic);
		$dynamicMethod = new ComposerProduct();
		$this->$method($dynamicMethod);
		mark('dynamicMethod', $dynamicMethod);
		$dynamicClass = new ComposerProduct();
		new $class($dynamicClass);
		mark('dynamicClass', $dynamicClass);
		$missing = new ComposerProduct();
		undeclaredFunction($missing);
		mark('missing', $missing);
		$anonymous = new ComposerProduct();
		new class ($anonymous) {

			public function __construct(ComposerProduct $product)
			{
			}

		};
		mark('anonymous', $anonymous);
		$anonymousReference = new ComposerProduct();
		new class ($anonymousReference) {

			public function __construct(?object &$product)
			{
				$product = null;
			}

		};
		mark('anonymousReference', $anonymousReference);
		$held = new ComposerProduct();
		$holder = new ComposerProduct();
		$holder->next($held);
		mark('held', $held);
		$heldReference = new ComposerProduct();
		$holder->replaces($heldReference);
		mark('heldReference', $heldReference);
		$offset = new ComposerProduct();
		$service->run([$offset]);
		mark('offset', $offset);
		$other = new ComposerProduct();
		$service->run($receiver);
		mark('other', $other);
		$counted = new ComposerProduct();
		is_object($counted);
		mark('counted', $counted);
	}

	private function replace(object &$replaced): void
	{
		$replaced = new stdClass();
	}

	public function fields(): void
	{
		$made = new stdClass();
		$made->self = $made;
		mark('field', $made->self);
	}

	/**
	 * @param mixed $value
	 */
	public function calledBack($value): void
	{
		mark('calledBack', ComposerOutside::modelled($value));
	}

	protected function factory(object $given): object
	{
		mark('given', $given);

		return $given;
	}

	/**
	 * @param mixed $value
	 */
	public function bodiless($value): void
	{
		mark('bodiless', ComposerBodiless::modelled($value));
	}

	/**
	 * @param mixed $value
	 */
	public function constructed($value): void
	{
		mark('constructed', ComposerOutside::constructed($value));
	}

	/**
	 * @param mixed $value
	 */
	public function undeclared($value): void
	{
		// @phpstan-ignore method.notFound
		mark('undeclared', $this->notDeclared($value));
	}

	public function boundClosure(): void
	{
		$row = static function ($first, $second): void {
			mark('first', $first);
			mark('second', $second);
		};
	}

	public function invokedParameter(): void
	{
		$this->runNow(static function (): void {
			mark('ranNow');
		});
		$this->runMaybe(static function (): void {
			mark('ranMaybe');
		});
	}

	/**
	 * @param callable(): void $callback
	 */
	private function runNow(callable $callback): void
	{
		$callback();
	}

	/**
	 * @param callable(): void $callback
	 */
	private function runMaybe(callable $callback): void
	{
		if ($this->flag) {
			$callback = static function (): void {
			};
		}

		$callback();
	}

	public function callSiteAllocations(): void
	{
		$first = $this->product();
		$second = $this->product();
		mark('twoCalls', $this->flag ? $first : $second);
		mark('oneCall', $this->flag ? $first : $first);
		mark('nested', $this->flag ? $this->wrapped() : $this->wrapped());
		mark('recursive', $this->products(3));
	}

	public function chainAllocations(): void
	{
		$traced = $this;
		$last = $this->product()->next($traced)->next($traced)->next($traced);
		mark('chain', $this->flag ? $last : ($this->flag ? $last->previous : $last->previous->previous));
	}

	private function product(): ComposerProduct
	{
		return new ComposerProduct();
	}

	private function wrapped(): ComposerProduct
	{
		return $this->product();
	}

	private function products(int $left): ComposerProduct
	{
		return $left === 0 ? new ComposerProduct() : $this->products($left - 1);
	}

	public function unidentifiedValues(object $given, int $count, ?ComposerProduct $maybe, $untyped, int|string $either, ComposerProduct|int $objectOr, ComposerProduct ...$rest): void
	{
		mark('given', $given);
		mark('count', $count);
		mark('maybe', $maybe);
		mark('untyped', $untyped);
		mark('either', $either);
		mark('objectOr', $objectOr);
		mark('rest', $rest);
		$ternary = $this->flag ? $this->kept : new ComposerProduct();
		mark('ternary', $ternary);
		$short = $this->kept ?: new ComposerProduct();
		mark('short', $short);
		$coalesced = $this->kept ?? new ComposerProduct();
		mark('coalesced', $coalesced);
		$assigned = new ComposerProduct();
		$assigned ??= $this->kept;
		mark('assigned', $assigned);
		$matched = match ($count) {
			1 => $this->kept,
			default => new ComposerProduct(),
		};
		mark('matched', $matched);
		$scalars = $this->flag ? 1 : new ComposerProduct();
		mark('scalars', $scalars);
		$this->takes($this->kept);
	}

	private function takes(object $taken): void
	{
		mark('taken', $taken);
	}

	public function unknownObjects(): void
	{
		$held = new ComposerProduct();
		if ($this->flag) {
			$held = $this->elsewhere();
		}

		mark('joined', $held);
		$looped = new ComposerProduct();
		foreach ($this->unread() as $looped) {
			mark('inLoop', $looped);
		}

		mark('afterLoop', $looped);
		mark('returned', $this->either());
		$scalar = 1;
		mark('scalar', $scalar);
	}

	private function either(): object
	{
		if ($this->flag) {
			return $this->elsewhere();
		}

		return new ComposerProduct();
	}

	private function elsewhere(): object
	{
		return ComposerOutside::make();
	}

	/**
	 * @return list<object>
	 */
	private function unread(): array
	{
		return ComposerOutside::items();
	}

	public function unrolledKnown(): void
	{
		foreach (self::KNOWN as $key => $name) {
			mark($name . '');
			mark($key . '');
		}

		foreach ($this->items as $item) {
			mark($item . '');
		}
	}

	public function unrolledVariants(): void
	{
		foreach (self::VARIANTS as $name) {
			mark($name . '');
		}
	}

	public function unrolledDuplicated(): void
	{
		foreach (self::DUPLICATED as $key => $name) {
			mark($key . '');
			mark($name . '');
		}

		foreach (['x' => 'first', 'x' => 'second', '1' => 'third', 1 => 'fourth', 'fifth'] as $key => $name) {
			mark($key . '');
			mark($name . '');
		}
	}

	public function unrolledDestructured(): void
	{
		foreach ([['a', ['b']], ['c', [1 => 'd', 0 => 'e']], 'f'] as [$first, [$second]]) {
			mark($first . '');
			mark($second . '');
			mark('ran');
		}

		foreach (self::PAIRS as ['k' => $pair]) {
			mark($pair . '');
		}
	}

	public function unrolledCalls(): void
	{
		foreach (['a', 'b'] as $name) {
			$this->keep($name);
			mark($name . '');
		}

		foreach (['c', 'd'] as $name) {
			strlen($name);
			mark($name . '');
		}

		foreach (self::KNOWN as $key => $name) {
			$this->keep($key);
			mark($key . '');
		}

		foreach (['e'] as $name) {
			$this->rewrite($name);
			mark($name . '');
		}

		foreach (['f'] as $name) {
			$this->elsewhere()->m($name);
			mark($name . '');
		}
	}

	public function resolvedIncludes(): void
	{
		$kept = new ComposerProduct();
		$replaced = new ComposerProduct();
		$nested = new ComposerProduct();
		include __DIR__ . '/Included/declares.php';
		mark('afterDeclares', $kept);
		include __DIR__ . '/Included/reads.php';
		mark('afterReads', $kept);
		include __DIR__ . '/Included/writes.php';
		mark('afterWrites', $replaced);
		mark('untouched', $kept);
		include __DIR__ . '/Included/includes.php';
		mark('afterNested', $nested);
	}

	private function keep(string $name): void
	{
	}

	private function rewrite(string &$name): void
	{
		$name = 'rewritten';
	}

	public function unrolledNot(): void
	{
		foreach (self::KNOWN as $name) {
			$name = 'rewritten';
			mark($name . '');
		}

		foreach (self::KNOWN as $name) {
			if ($this->flag) {
				continue;
			}

			mark($name . '');
		}

		foreach (self::KNOWN as $name => $name) {
			mark($name . '');
		}
	}

	public function unrolledUnpacked(): void
	{
		foreach ([...self::KNOWN] as $name) {
			mark($name . '');
		}
	}

}
