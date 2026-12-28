<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use function array_key_exists;
use function array_pop;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function defined;
use function explode;
use function in_array;
use function is_array;
use function ltrim;
use function preg_match;
use function preg_replace;
use function sort;
use function str_replace;
use function strncasecmp;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;
use const SORT_STRING;
use const T_ABSTRACT;
use const T_AND_EQUAL;
use const T_ARRAY;
use const T_AS;
use const T_ATTRIBUTE;
use const T_CLASS;
use const T_COALESCE_EQUAL;
use const T_COMMENT;
use const T_CONCAT_EQUAL;
use const T_CONST;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_CURLY_OPEN;
use const T_DEC;
use const T_DIV_EQUAL;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_DOUBLE_ARROW;
use const T_DOUBLE_COLON;
use const T_ENUM;
use const T_EXIT;
use const T_EXTENDS;
use const T_FINAL;
use const T_FUNCTION;
use const T_IF;
use const T_IMPLEMENTS;
use const T_INC;
use const T_INTERFACE;
use const T_LIST;
use const T_LNUMBER;
use const T_MINUS_EQUAL;
use const T_MOD_EQUAL;
use const T_MUL_EQUAL;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_NAMESPACE;
use const T_NEW;
use const T_NS_SEPARATOR;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_OPEN_TAG;
use const T_OR_EQUAL;
use const T_PLUS_EQUAL;
use const T_POW_EQUAL;
use const T_PRIVATE;
use const T_PROTECTED;
use const T_PUBLIC;
use const T_READONLY;
use const T_RETURN;
use const T_SL_EQUAL;
use const T_SR_EQUAL;
use const T_STATIC;
use const T_STRING;
use const T_TRAIT;
use const T_UNSET;
use const T_USE;
use const T_VARIABLE;
use const T_WHITESPACE;
use const T_XOR_EQUAL;

/**
 * What a file declares of the class hierarchy and what it doubles, read from its tokens in code that may run: every
 * class-like with what it declares and writes, the literal class_alias() pairs, the classes test-double APIs are handed.
 *
 * @phpstan-type Method array{string, string, bool, bool, bool}
 * @phpstan-type Constant array{string, bool}
 * @phpstan-type Adaptation array{string, string|null, string|null, bool}
 * @phpstan-type ClassLike array{kind: string, name: string|null, parent: string|null, supertypes: list<string>, traits: list<string>, adaptations: list<Adaptation>, methods: array<string, Method>, constants: array<string, Constant>, writes: list<string>, accesses: list<string>, final: bool, abstract: bool, conditional: bool, line: int, constructor: bool|null}
 * @phpstan-type Facts array{classes: list<ClassLike>, aliases: list<array{string, string}>, doubles: list<array{string, string, int}>, unknownDoubles: list<array{string, int}>}
 *
 * @internal
 */
final class DeclarationScanner
{

	public const CLASS_ = 'class';

	public const INTERFACE_ = 'interface';

	public const TRAIT_ = 'trait';

	public const ENUM_ = 'enum';

	/**
	 * Test-double APIs taking the doubled class as their first argument (PHPUnit, Mockery, Prophecy, Phake), by lowercase
	 * method or function name.
	 */
	private const DOUBLES = [
		'createmock' => true,
		'createstub' => true,
		'createpartialmock' => true,
		'createconfiguredmock' => true,
		'createconfiguredstub' => true,
		'createmockforintersectionofinterfaces' => true,
		'createstubforintersectionofinterfaces' => true,
		'createtestproxy' => true,
		'getmockbuilder' => true,
		'getmockforabstractclass' => true,
		'getmockfortrait' => true,
		'getmockclass' => true,
		'prophesize' => true,
		'mock' => true,
		'spy' => true,
		'partialmock' => true,
		'instancemock' => true,
	];

	/** Test-double APIs taking the doubled class as their second argument (Mockery's namedMock('Name', Parent::class)). */
	private const SECOND_ARGUMENT_DOUBLES = ['namedmock' => true];

	/**
	 * The properties a body may write, by name (`*` for a dynamic name): assigned, incremented or decremented, taken by
	 * reference, a `foreach` or destructuring target, or a bare call argument (`unset()` included).
	 */
	public const WRITES = 'writes';

	/**
	 * The properties a body accesses at all, read or written, by name (`*` for a dynamic name): every `->p`, `?->p` or
	 * `::$p` that is no method call.
	 */
	public const ACCESSES = 'accesses';

	private const ASSIGNMENTS = [
		T_AND_EQUAL,
		T_COALESCE_EQUAL,
		T_CONCAT_EQUAL,
		T_DIV_EQUAL,
		T_MINUS_EQUAL,
		T_MOD_EQUAL,
		T_MUL_EQUAL,
		T_OR_EQUAL,
		T_PLUS_EQUAL,
		T_POW_EQUAL,
		T_SL_EQUAL,
		T_SR_EQUAL,
		T_XOR_EQUAL,
		T_INC,
		T_DEC,
	];

	/** The APIs reading Mockery's string syntax: `'X, Y'`, `'X[m]'`, `'overload:X'`, `'alias:X'`. */
	private const MOCKERY = ['mock' => true, 'spy' => true, 'namedmock' => true, 'instancemock' => true];

	/** @var array<int, array{0: int, 1: string, 2: int}|string> */
	private array $tokens;

	private int $count;

	private bool $members;

	private string $namespace = '';

	/** @var array<string, string> */
	private array $uses = [];

	/** @var list<ClassLike> */
	private array $classes = [];

	/** @var array<int, int> body brace index => class index */
	private array $bodies = [];

	/** @var list<array{int, int}> class index, depth of its body */
	private array $open = [];

	/** @var list<array{string, string}> */
	private array $aliases = [];

	/** @var list<array{string, string, int}> */
	private array $doubles = [];

	/** @var list<array{string, int}> */
	private array $unknownDoubles = [];

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function __construct(array $tokens, bool $members)
	{
		$this->members = $members;
		$this->tokens = $tokens;
		$this->count = count($tokens);
	}

	/**
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 * @return Facts
	 */
	public static function ofTokens(array $tokens): array
	{
		$scanner = new self($tokens, true);
		$scanner->scan();

		return [
			'classes' => $scanner->classes,
			'aliases' => $scanner->aliases,
			'doubles' => $scanner->doubles,
			'unknownDoubles' => $scanner->unknownDoubles,
		];
	}

	/**
	 * The named class-likes without what they declare, for a fraction of the price.
	 *
	 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
	 * @return array<string, list<string>|null> the parent, interfaces and traits by the name in lower case, null of a name declared more than once
	 */
	public static function ancestorsIn(array $tokens): array
	{
		$scanner = new self($tokens, false);
		$scanner->scan();
		$ancestors = [];
		foreach ($scanner->classes as $class) {
			if ($class['name'] !== null) {
				$name = strtolower($class['name']);
				$ancestors[$name] = array_key_exists($name, $ancestors) ? null : self::ancestorsOf($class);
			}
		}

		return $ancestors;
	}

	/**
	 * @param ClassLike $class
	 * @return list<string>
	 */
	public static function ancestorsOf(array $class): array
	{
		$ancestors = [...$class['supertypes'], ...$class['traits']];
		if ($class['parent'] !== null) {
			$ancestors[] = $class['parent'];
		}

		return $ancestors;
	}

	private function scan(): void
	{
		$depth = 0;
		$namespaceDepth = 0;
		for ($i = 0; $i < $this->count; $i++) {
			$token = $this->tokens[$i];
			if (!is_array($token)) {
				if ($token === '{') {
					$depth++;
					if (array_key_exists($i, $this->bodies)) {
						$this->open[] = [$this->bodies[$i], $depth];
					}
				} elseif ($token === '}') {
					$last = $this->open[count($this->open) - 1] ?? null;
					if ($last !== null && $last[1] === $depth) {
						array_pop($this->open);
					}

					$depth--;
				}

				continue;
			}

			$id = $token[0];
			if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
				$depth++;

				continue;
			}

			if ($id === T_NAMESPACE && $this->isNamespaceDeclaration($i)) {
				[$this->namespace, $end] = $this->namespaceAt($i + 1);
				$this->uses = [];
				$namespaceDepth = $this->tokens[$end] === '{' ? $depth + 1 : $depth;

				continue;
			}

			$class = $this->open[count($this->open) - 1] ?? null;
			if ($id === T_IF) {
				$dead = $this->deadBlockEnd($i);
				if ($dead !== null) {
					$i = $dead;

					continue;
				}
			}

			if (
				($id === T_RETURN || $id === T_EXIT)
				&& $class === null
				&& $depth === $namespaceDepth
				&& $this->startsStatement($i)
			) {
				break;
			}

			$inClassBody = $class !== null && $class[1] === $depth;
			if ($id === T_USE) {
				if ($inClassBody) {
					$this->traitUse($i, $class[0]);
				} elseif ($class === null && $depth === $namespaceDepth) {
					$this->importAt($i + 1);
				}

				continue;
			}

			if (!$this->members && !self::isClassLike($id)) {
				continue;
			}

			if ($id === T_FUNCTION && $inClassBody) {
				$this->method($i, $class[0]);

				continue;
			}

			if ($id === T_CONST && $inClassBody) {
				$this->constant($i, $class[0]);

				continue;
			}

			if (self::isClassLike($id)) {
				$this->classLike($i, $depth !== $namespaceDepth);

				continue;
			}

			$name = $this->nameText($token);
			if ($name === null) {
				continue;
			}

			$lower = strtolower(ltrim($name, '\\'));
			if ($lower === 'class_alias' && $this->isFunctionCall($i)) {
				$this->classAlias($i);
			} elseif (isset(self::DOUBLES[$lower]) && $this->isCall($i)) {
				$this->double($i, $lower, 0, $token[2]);
			} elseif (isset(self::SECOND_ARGUMENT_DOUBLES[$lower]) && $this->isCall($i)) {
				$this->double($i, $lower, 1, $token[2]);
			}
		}
	}

	private static function isClassLike(int $token): bool
	{
		return $token === T_CLASS
			|| $token === T_INTERFACE
			|| $token === T_TRAIT
			|| (defined('T_ENUM') && $token === T_ENUM);
	}

	private function classLike(int $i, bool $conditional): void
	{
		$token = $this->tokens[$i];
		assert(is_array($token));
		$previous = $this->previous($i - 1);
		if (is_array($previous) && $previous[0] === T_DOUBLE_COLON) {
			return;
		}

		$anonymous = is_array($previous) && $previous[0] === T_NEW;
		if (!$anonymous && $previous === ']' && defined('T_ATTRIBUTE')) {
			$anonymous = $this->newBeforeAttributes($i - 1);
		}

		$kind = self::CLASS_;
		if ($token[0] === T_INTERFACE) {
			$kind = self::INTERFACE_;
		} elseif ($token[0] === T_TRAIT) {
			$kind = self::TRAIT_;
		} elseif ($token[0] !== T_CLASS) {
			$kind = self::ENUM_;
		}

		$j = $this->skip($i + 1);
		$name = null;
		if (!$anonymous) {
			$nameToken = $this->tokens[$j] ?? null;
			if (!is_array($nameToken) || $nameToken[0] !== T_STRING) {
				return;
			}

			$name = $this->namespace === '' ? $nameToken[1] : $this->namespace . '\\' . $nameToken[1];
			$j = $this->skip($j + 1);
		} elseif (($this->tokens[$j] ?? null) === '(') {
			$j = $this->skip($this->closing($j) + 1);
		}

		$parent = null;
		$supertypes = [];
		while ($j < $this->count) {
			$current = $this->tokens[$j];
			if ($current === '{') {
				break;
			}

			if ($current === ':' && $kind === self::ENUM_) {
				// The backing type of an enum.
				[, $j] = $this->readName($this->skip($j + 1));
				$j = $this->skip($j);

				continue;
			}

			if (is_array($current) && ($current[0] === T_EXTENDS || $current[0] === T_IMPLEMENTS)) {
				$extends = $current[0] === T_EXTENDS;
				$j = $this->skip($j + 1);
				while (true) {
					[$raw, $j] = $this->readName($j);
					if ($raw === null) {
						break;
					}

					$resolved = $this->resolve($raw);
					if ($extends && $kind === self::CLASS_) {
						$parent = $resolved;
					} else {
						$supertypes[] = $resolved;
					}

					$j = $this->skip($j);
					if (($this->tokens[$j] ?? null) !== ',') {
						break;
					}

					$j = $this->skip($j + 1);
				}

				continue;
			}

			return;
		}

		if ($j >= $this->count) {
			return;
		}

		$this->bodies[$j] = count($this->classes);
		[$writes, $accesses] = $this->members ? $this->propertyAccesses($j, $this->closing($j)) : [[], []];
		$this->classes[] = [
			'kind' => $kind,
			'name' => $name,
			'parent' => $parent,
			'supertypes' => $supertypes,
			'traits' => [],
			'adaptations' => [],
			'methods' => [],
			'constants' => [],
			'writes' => $writes,
			'accesses' => $accesses,
			'final' => $this->hasModifier($i - 1, T_FINAL),
			'abstract' => $this->hasModifier($i - 1, T_ABSTRACT),
			'conditional' => $conditional && !$anonymous,
			'line' => $token[2],
			'constructor' => null,
		];
	}

	private function method(int $i, int $class): void
	{
		$j = $this->skip($i + 1);
		$ampersand = $this->tokens[$j] ?? null;
		if ($ampersand === '&' || (is_array($ampersand) && $ampersand[1] === '&')) {
			$j = $this->skip($j + 1);
		}

		$nameToken = $this->tokens[$j] ?? null;
		if (!is_array($nameToken)) {
			return;
		}

		$name = $nameToken[1];
		$visibility = 'public';
		$final = false;
		$abstract = false;
		$static = false;
		for ($k = $i - 1; $k >= 0; $k--) {
			$token = $this->tokens[$k];
			if (!is_array($token)) {
				break;
			}

			if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			if ($token[0] === T_PRIVATE) {
				$visibility = 'private';
			} elseif ($token[0] === T_PROTECTED) {
				$visibility = 'protected';
			} elseif ($token[0] === T_FINAL) {
				$final = true;
			} elseif ($token[0] === T_ABSTRACT) {
				$abstract = true;
			} elseif ($token[0] === T_STATIC) {
				$static = true;
			} elseif ($token[0] !== T_PUBLIC && !(defined('T_READONLY') && $token[0] === T_READONLY)) {
				break;
			}
		}

		$lower = strtolower($name);
		$entry = $this->classes[$class];
		$entry['methods'][$lower] = [$name, $visibility, $final, $abstract, $static];
		if ($lower === '__construct') {
			$entry['constructor'] = $this->callsParentConstructor($j);
		}

		$this->classes[$class] = $entry;
	}

	/** `[final] [visibility] const [type] A = ..., B = ...;`: each name with its visibility and `final`. */
	private function constant(int $i, int $class): void
	{
		$visibility = 'public';
		$final = false;
		for ($k = $i - 1; $k >= 0; $k--) {
			$token = $this->tokens[$k];
			if (!is_array($token)) {
				break;
			}

			if ($token[0] === T_PRIVATE) {
				$visibility = 'private';
			} elseif ($token[0] === T_PROTECTED) {
				$visibility = 'protected';
			} elseif ($token[0] === T_FINAL) {
				$final = true;
			} elseif (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_PUBLIC], true)) {
				break;
			}
		}

		$entry = $this->classes[$class];
		for ($j = $this->skip($i + 1); $j < $this->count && $this->tokens[$j] !== ';'; $j++) {
			$token = $this->tokens[$j];
			if ($token === '(' || $token === '[' || $token === '{') {
				$j = $this->closing($j);
			} elseif (
				is_array($token)
				&& !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
				&& ($this->tokens[$this->skip($j + 1)] ?? null) === '='
			) {
				$entry['constants'][$token[1]] = [$visibility, $final];
			}
		}

		$this->classes[$class] = $entry;
	}

	/**
	 * The properties the body between the braces may write (WRITES) and those it accesses (ACCESSES), each sorted; a class
	 * declared inside counts too.
	 *
	 * @return array{list<string>, list<string>}
	 */
	private function propertyAccesses(int $open, int $close): array
	{
		$writes = [];
		$accesses = [];
		/** @var list<array{string, int}|null> $brackets */
		$brackets = [null];
		/** @var list<list<string>> $accessed */
		$accessed = [[]];
		for ($k = $open + 1; $k < $close; $k++) {
			$token = $this->tokens[$k];
			if (
				$token === '('
				|| $token === '['
				|| $token === '{'
				|| (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
				|| (is_array($token) && defined('T_ATTRIBUTE') && $token[0] === T_ATTRIBUTE)
			) {
				$brackets[] = $token === '[' || $token === '(' ? [$token, $k] : null;
				$accessed[] = [];

				continue;
			}

			if ($token === ')' || $token === ']' || $token === '}') {
				$bracket = array_pop($brackets);
				$names = array_pop($accessed) ?? [];
				if ($bracket !== null && $this->destructures($bracket[0], $bracket[1], $k)) {
					foreach ($names as $name) {
						$writes[] = $name;
					}
				}

				$last = count($accessed) - 1;
				foreach ($names as $name) {
					$accessed[$last][] = $name;
				}

				continue;
			}

			if (!is_array($token)) {
				continue;
			}

			$name = null;
			$end = $k;
			if (
				$token[0] === T_OBJECT_OPERATOR
				|| (defined('T_NULLSAFE_OBJECT_OPERATOR') && $token[0] === T_NULLSAFE_OBJECT_OPERATOR)
			) {
				$end = $this->skip($k + 1);
				$nameToken = $this->tokens[$end] ?? null;
				if ($nameToken === '{') {
					$name = '*';
					$end = $this->closing($end);
				} elseif (is_array($nameToken) && $nameToken[0] === T_VARIABLE) {
					$name = '*';
				} elseif (is_array($nameToken)) {
					$name = $nameToken[1];
				}
			} elseif ($token[0] === T_DOUBLE_COLON) {
				$end = $this->skip($k + 1);
				$nameToken = $this->tokens[$end] ?? null;
				if (is_array($nameToken) && $nameToken[0] === T_VARIABLE) {
					$name = substr($nameToken[1], 1);
				} elseif ($nameToken === '$') {
					$name = '*';
				}
			}

			if ($name === null) {
				continue;
			}

			$after = $this->skip($end + 1);
			if (($this->tokens[$after] ?? null) !== '(') {
				$accesses[] = $name;
			}

			while (($this->tokens[$after] ?? null) === '[' || ($this->tokens[$after] ?? null) === '{') {
				$after = $this->skip($this->closing($after) + 1);
			}

			$next = $this->tokens[$after] ?? null;
			if (
				$next === '('
				|| (
					is_array($next)
					&& (
						in_array($next[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
						|| (defined('T_NULLSAFE_OBJECT_OPERATOR') && $next[0] === T_NULLSAFE_OBJECT_OPERATOR)
					)
				)
			) {
				continue;
			}

			$accessed[count($accessed) - 1][] = $name;
			$previous = $this->previous($this->chainStart($k) - 1);
			$bracket = $brackets[count($brackets) - 1];
			if (
				$next === '='
				|| (is_array($next) && in_array($next[0], self::ASSIGNMENTS, true))
				|| $previous === '&'
				|| (is_array($previous) && ($previous[1] === '&' || in_array($previous[0], [T_INC, T_DEC, T_AS], true)))
				|| (
					($previous === '(' || $previous === ',')
					&& ($next === ')' || $next === ',')
					&& $bracket !== null
					&& $bracket[0] === '('
					&& $this->isArgumentList($bracket[1])
				)
			) {
				$writes[] = $name;
			}
		}

		$writes = array_values(array_unique($writes));
		sort($writes, SORT_STRING);
		$accesses = array_values(array_unique([...$accesses, ...$writes]));
		sort($accesses, SORT_STRING);

		return [$writes, $accesses];
	}

	/** Whether the `[...]` or `(...)` closed at $close is a destructuring target: `[...] =`, `list(...) =`, `as [...]`. */
	private function destructures(string $bracket, int $open, int $close): bool
	{
		$next = $this->tokens[$this->skip($close + 1)] ?? null;
		if ($bracket === '(') {
			$before = $this->previous($open - 1);

			return is_array($before) && $before[0] === T_LIST && ($next === '=' || $next === ')');
		}

		$before = $this->previous($open - 1);

		return $next === '=' || (is_array($before) && in_array($before[0], [T_AS, T_DOUBLE_ARROW], true));
	}

	/** Whether the `(` at $open opens the arguments of a call (or of `unset()`, `list()`), not a condition or a group. */
	private function isArgumentList(int $open): bool
	{
		$before = $this->previous($open - 1);
		if ($before === ')' || $before === ']' || $before === '}') {
			return true;
		}

		return is_array($before) && ($this->isNamePart($before) || in_array($before[0], [T_UNSET, T_LIST], true));
	}

	/**
	 * @param array{0: int, 1: string, 2: int} $token
	 */
	private function isNamePart(array $token): bool
	{
		return in_array($token[0], [T_VARIABLE, T_STRING, T_STATIC, T_NS_SEPARATOR], true)
			|| (defined('T_NAME_FULLY_QUALIFIED') && $token[0] === T_NAME_FULLY_QUALIFIED)
			|| (defined('T_NAME_QUALIFIED') && $token[0] === T_NAME_QUALIFIED)
			|| (defined('T_NAME_RELATIVE') && $token[0] === T_NAME_RELATIVE);
	}

	/** The first token of the access chain whose operator is at $operator: `$a->b[1]->c()::$d` back to `$a`. */
	private function chainStart(int $operator): int
	{
		$k = $operator;
		while ($k > 0) {
			$previous = $k - 1;
			while (
				$previous > 0
				&& is_array($this->tokens[$previous])
				&& in_array($this->tokens[$previous][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
			) {
				$previous--;
			}

			$token = $this->tokens[$previous];
			if ($token === ']' || $token === ')') {
				$previous = $this->opening($previous);
			} elseif (
				!is_array($token)
				|| (
					!$this->isNamePart($token)
					&& !in_array($token[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
					&& !(defined('T_NULLSAFE_OBJECT_OPERATOR') && $token[0] === T_NULLSAFE_OBJECT_OPERATOR)
				)
			) {
				return $k;
			}

			$k = $previous;
		}

		return $k; // @codeCoverageIgnore a file's first token is no name part, the loop returns at it
	}

	/** The index of the bracket opening the one closing at $close. */
	private function opening(int $close): int
	{
		$depth = 0;
		for ($k = $close; $k >= 0; $k--) {
			$token = $this->tokens[$k];
			if ($token === ')' || $token === ']' || $token === '}') {
				$depth++;
			} elseif (
				$token === '('
				|| $token === '['
				|| $token === '{'
				|| (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
				|| (is_array($token) && defined('T_ATTRIBUTE') && $token[0] === T_ATTRIBUTE)
			) {
				$depth--;
				if ($depth === 0) {
					return $k;
				}
			}
		}

		return 0; // @codeCoverageIgnore every closer of a class body has its opener in the body
	}

	/** Whether the body of the constructor declared at the name token calls parent::__construct() anywhere. */
	private function callsParentConstructor(int $j): bool
	{
		$k = $j;
		for (; $k < $this->count && $this->tokens[$k] !== '{' && $this->tokens[$k] !== ';'; $k++) {
			if ($this->tokens[$k] === '(') {
				$k = $this->closing($k);
			}
		}

		if (($this->tokens[$k] ?? null) !== '{') {
			return false;
		}

		$end = $this->closing($k);
		for ($m = $k; $m < $end; $m++) {
			$token = $this->tokens[$m];
			if (!is_array($token) || $token[0] !== T_STRING || strtolower($token[1]) !== 'parent') {
				continue;
			}

			$colon = $this->skip($m + 1);
			$method = $this->skip($colon + 1);
			$methodToken = $this->tokens[$method] ?? null;
			if (
				is_array($this->tokens[$colon] ?? null)
				&& $this->tokens[$colon][0] === T_DOUBLE_COLON
				&& is_array($methodToken)
				&& strtolower($methodToken[1]) === '__construct'
			) {
				return true;
			}
		}

		return false;
	}

	private function traitUse(int $i, int $class): void
	{
		$j = $this->skip($i + 1);
		while ($j < $this->count) {
			[$raw, $j] = $this->readName($j);
			if ($raw === null) {
				return;
			}

			$entry = $this->classes[$class];
			$entry['traits'][] = $this->resolve($raw);
			$this->classes[$class] = $entry;
			$j = $this->skip($j);
			if (($this->tokens[$j] ?? null) !== ',') {
				break;
			}

			$j = $this->skip($j + 1);
		}

		if (($this->tokens[$j] ?? null) !== '{') {
			return;
		}

		// The adaptations: `m as alias`, `T::m as protected alias`, `m as protected`.
		$end = $this->closing($j);
		for ($k = $j + 1; $k < $end; $k++) {
			$token = $this->tokens[$k];
			if (!is_array($token) || $token[0] !== T_AS) {
				continue;
			}

			$method = $this->tokens[$this->last($k - 1, $j)] ?? null;
			if (!is_array($method) || $method[0] !== T_STRING) {
				continue;
			}

			$visibility = null;
			$final = false;
			$next = $this->skip($k + 1);
			$nextToken = $this->tokens[$next] ?? null;
			while (is_array($nextToken) && in_array($nextToken[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_FINAL], true)) {
				if ($nextToken[0] === T_FINAL) {
					$final = true;
				} else {
					$visibility = strtolower($nextToken[1]);
				}

				$next = $this->skip($next + 1);
				$nextToken = $this->tokens[$next] ?? null;
			}

			$entry = $this->classes[$class];
			$entry['adaptations'][] = [
				$method[1],
				is_array($nextToken) && $nextToken[0] === T_STRING ? $nextToken[1] : null,
				$visibility,
				$final,
			];
			$this->classes[$class] = $entry;
		}
	}

	private function classAlias(int $i): void
	{
		$arguments = $this->arguments($this->skip($i + 1));
		if (count($arguments) < 2) {
			return;
		}

		$original = $this->literalClass($arguments[0][0], $arguments[0][1]);
		$alias = $this->literalClass($arguments[1][0], $arguments[1][1]);
		if ($original !== null && $alias !== null && count($original) === 1 && count($alias) === 1) {
			$this->aliases[] = [$original[0], $alias[0]];
		}
	}

	private function double(int $i, string $api, int $position, int $line): void
	{
		$arguments = $this->arguments($this->skip($i + 1));
		$argument = $arguments[$position] ?? null;
		$classes = $argument === null
			? null
			: $this->literalClass($argument[0], $argument[1], isset(self::MOCKERY[$api]));
		if ($classes === null) {
			$this->unknownDoubles[] = [$api, $line];

			return;
		}

		foreach ($classes as $class) {
			$this->doubles[] = [$class, $api, $line];
		}
	}

	/**
	 * The class names an argument spells literally: `X::class`, a string (Mockery's `'X, Y'`, `'X[m]'`, `'overload:X'`,
	 * `'alias:X'`), `new X`, an array of those; null for anything else.
	 *
	 * @return list<string>|null
	 */
	private function literalClass(int $start, int $end, bool $mockerySyntax = true): ?array
	{
		$start = $this->skip($start);
		$last = $this->last($end - 1, $start);
		$token = $this->tokens[$start] ?? null;
		if ($token === '[' || (is_array($token) && $token[0] === T_ARRAY)) {
			$open = $token === '[' ? $start : $this->skip($start + 1);
			$close = $this->closing($open);
			if ($close !== $last) {
				return null;
			}

			$classes = [];
			foreach ($this->arguments($open) as [$itemStart, $itemEnd]) {
				$item = $this->literalClass($itemStart, $itemEnd, $mockerySyntax);
				if ($item === null) {
					return null;
				}

				foreach ($item as $class) {
					$classes[] = $class;
				}
			}

			return $classes;
		}

		if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && $start === $last) {
			$value = self::stringValue($token[1]);
			if ($value === null) {
				return null;
			}

			if ($mockerySyntax) {
				$value = (string) preg_replace('~^(overload|alias):~i', '', $value);
			}

			$classes = [];
			foreach ($mockerySyntax ? explode(',', $value) : [$value] as $part) {
				if ($mockerySyntax) {
					$part = (string) preg_replace('~\\[[^\\]]*\\]\\s*$~', '', $part);
				}

				$part = ltrim(trim($part), '\\');
				if ($part === '' || preg_match('~^[a-z_\\x80-\\xff][\\w\\x80-\\xff\\\\]*$~i', $part) !== 1) {
					return null;
				}

				$classes[] = $part;
			}

			return $classes;
		}

		if (is_array($token) && $token[0] === T_NEW) {
			[$raw, $next] = $this->readName($this->skip($start + 1));
			if ($raw === null) {
				return null;
			}

			$next = $this->skip($next);
			if (($this->tokens[$next] ?? null) === '(') {
				$next = $this->closing($next) + 1;
			}

			return $this->last($end - 1, $start) < $next ? [$this->resolve($raw)] : null;
		}

		[$raw, $next] = $this->readName($start);
		if ($raw === null) {
			return null;
		}

		$colon = $this->skip($next);
		$class = $this->skip($colon + 1);
		$colonToken = $this->tokens[$colon] ?? null;
		$classToken = $this->tokens[$class] ?? null;
		if (
			is_array($colonToken)
			&& $colonToken[0] === T_DOUBLE_COLON
			&& is_array($classToken)
			&& strtolower($classToken[1]) === 'class'
			&& $class === $last
		) {
			$lower = strtolower($raw);

			return $lower === 'self' || $lower === 'static' || $lower === 'parent' ? null : [$this->resolve($raw)];
		}

		return null;
	}

	/** The value of a string literal; null for one interpolating variables. */
	private static function stringValue(string $literal): ?string
	{
		$body = substr($literal, 1, -1);
		if ($literal[0] === "'") {
			return str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
		}

		return strpos($body, '$') !== false ? null : str_replace(['\\\\', '\\"'], ['\\', '"'], $body);
	}

	/**
	 * The arguments of the call whose `(` is at $open, each as its first and one-past-last token index.
	 *
	 * @return list<array{int, int}>
	 */
	private function arguments(int $open): array
	{
		if (($this->tokens[$open] ?? null) !== '(' && ($this->tokens[$open] ?? null) !== '[') {
			return [];
		}

		$close = $this->closing($open);
		$arguments = [];
		$start = $open + 1;
		for ($k = $open + 1; $k < $close; $k++) {
			$token = $this->tokens[$k];
			if ($token === '(' || $token === '[' || $token === '{') {
				$k = $this->closing($k);
			} elseif ($token === ',') {
				$arguments[] = [$start, $k];
				$start = $k + 1;
			}
		}

		if ($this->skip($start) < $close) {
			$arguments[] = [$start, $close];
		}

		return $arguments;
	}

	/** The index of the bracket closing the one at $open, counting (), [] and {} together. */
	private function closing(int $open): int
	{
		$depth = 0;
		for ($k = $open; $k < $this->count; $k++) {
			$token = $this->tokens[$k];
			if ($token === '(' || $token === '[' || $token === '{') {
				$depth++;
			} elseif (is_array($token) && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES)) {
				$depth++;
			} elseif (is_array($token) && defined('T_ATTRIBUTE') && $token[0] === T_ATTRIBUTE) {
				$depth++;
			} elseif ($token === ')' || $token === ']' || $token === '}') {
				$depth--;
				if ($depth === 0) {
					return $k;
				}
			}
		}

		return $this->count;
	}

	/** The closing brace of the block of `if (false)` or `if (0)` at $i; null for any other if. */
	private function deadBlockEnd(int $i): ?int
	{
		$open = $this->skip($i + 1);
		if (($this->tokens[$open] ?? null) !== '(') {
			return null;
		}

		$literal = $this->skip($open + 1);
		$token = $this->tokens[$literal] ?? null;
		// Before PHP 8 `\false` is a separator and the name.
		if (is_array($token) && $token[0] === T_NS_SEPARATOR) {
			$literal = $this->skip($literal + 1);
			$token = $this->tokens[$literal] ?? null;
		}

		$never = is_array($token) && (
			($token[0] === T_LNUMBER && $token[1] === '0')
			|| (
				($token[0] === T_STRING || (defined('T_NAME_FULLY_QUALIFIED') && $token[0] === T_NAME_FULLY_QUALIFIED))
				&& strtolower(ltrim($token[1], '\\')) === 'false'
			)
		);
		if (!$never) {
			return null;
		}

		$close = $this->skip($literal + 1);
		$brace = $this->skip($close + 1);
		if (($this->tokens[$close] ?? null) !== ')' || ($this->tokens[$brace] ?? null) !== '{') {
			return null;
		}

		return $this->closing($brace);
	}

	private function startsStatement(int $i): bool
	{
		$previous = $this->previous($i - 1);

		return $previous === null
			|| $previous === ';'
			|| $previous === '{'
			|| $previous === '}'
			|| (is_array($previous) && $previous[0] === T_OPEN_TAG);
	}

	private function isNamespaceDeclaration(int $i): bool
	{
		$next = $this->tokens[$this->skip($i + 1)] ?? null;

		return $next === '{' || (is_array($next) && $next[0] !== T_NS_SEPARATOR);
	}

	/**
	 * @return array{string, int}
	 */
	private function namespaceAt(int $start): array
	{
		$namespace = '';
		for ($k = $start; $k < $this->count; $k++) {
			$token = $this->tokens[$k];
			if ($token === ';' || $token === '{') {
				return [$namespace, $k];
			}

			if (is_array($token) && $this->nameText($token) !== null) {
				$namespace .= $token[1];
			} elseif (is_array($token) && $token[0] === T_NS_SEPARATOR) {
				$namespace .= '\\';
			}
		}

		return [$namespace, $this->count - 1];
	}

	/** A top-level `use`: class imports, groups included; `use function` and `use const` import no class. */
	private function importAt(int $start): void
	{
		$j = $this->skip($start);
		$token = $this->tokens[$j] ?? null;
		if ($token === '(' || (is_array($token) && in_array(strtolower($token[1]), ['function', 'const'], true))) {
			return;
		}

		while ($j < $this->count) {
			[$raw, $j] = $this->readName($j);
			if ($raw === null) {
				return;
			}

			$j = $this->skip($j);
			if (($this->tokens[$j] ?? null) === '{' || substr($raw, -1) === '\\') {
				$prefix = ltrim($raw, '\\');
				if (($this->tokens[$j] ?? null) === '{') {
					$j = $this->skip($j + 1);
				}

				while ($j < $this->count && $this->tokens[$j] !== '}') {
					$itemToken = $this->tokens[$j];
					if (is_array($itemToken) && in_array(strtolower($itemToken[1]), ['function', 'const'], true)) {
						$j = $this->skipItem($j);

						continue;
					}

					[$item, $j] = $this->readName($j);
					if ($item === null) {
						$j = $this->skip($j + 1);

						continue;
					}

					$j = $this->addImport(ltrim($prefix, '\\') . '\\' . ltrim($item, '\\'), $this->skip($j));
					if (($this->tokens[$j] ?? null) === ',') {
						$j = $this->skip($j + 1);
					}
				}

				return;
			}

			$j = $this->addImport(ltrim($raw, '\\'), $j);
			if (($this->tokens[$j] ?? null) !== ',') {
				return;
			}

			$j = $this->skip($j + 1);
		}
	}

	private function skipItem(int $j): int
	{
		while ($j < $this->count && $this->tokens[$j] !== ',' && $this->tokens[$j] !== '}') {
			$j++;
		}

		return ($this->tokens[$j] ?? null) === ',' ? $this->skip($j + 1) : $j;
	}

	private function addImport(string $name, int $j): int
	{
		$name = (string) preg_replace('~\\\\+~', '\\', $name);
		$alias = $name;
		$separator = strrpos($name, '\\');
		if ($separator !== false) {
			$alias = substr($name, $separator + 1);
		}

		$token = $this->tokens[$j] ?? null;
		if (is_array($token) && $token[0] === T_AS) {
			$aliasToken = $this->tokens[$this->skip($j + 1)] ?? null;
			if (is_array($aliasToken)) {
				$alias = $aliasToken[1];
				$j = $this->skip($this->skip($j + 1) + 1);
			}
		}

		$this->uses[strtolower($alias)] = $name;

		return $j;
	}

	/**
	 * A name starting at $j (after whitespace): its text as written and the index after it.
	 *
	 * @return array{string|null, int}
	 */
	private function readName(int $j): array
	{
		$j = $this->skip($j);
		$name = '';
		while ($j < $this->count) {
			$token = $this->tokens[$j];
			if (!is_array($token)) {
				break;
			}

			if ($token[0] === T_NS_SEPARATOR) {
				$name .= '\\';
			} elseif ($token[0] === T_NAMESPACE && $name === '') {
				$name .= 'namespace';
			} elseif ($this->nameText($token) !== null && ($name === '' || substr($name, -1) === '\\')) {
				$name .= $token[1];
			} else {
				break;
			}

			$j++;
		}

		return [$name === '' ? null : $name, $j];
	}

	private function resolve(string $raw): string
	{
		if ($raw[0] === '\\') {
			return ltrim($raw, '\\');
		}

		if (strncasecmp($raw, 'namespace\\', 10) === 0) {
			return ltrim($this->namespace . '\\' . substr($raw, 10), '\\');
		}

		$separator = strpos($raw, '\\');
		$first = strtolower($separator === false ? $raw : substr($raw, 0, $separator));
		if (isset($this->uses[$first])) {
			return $this->uses[$first] . ($separator === false ? '' : substr($raw, $separator));
		}

		return $this->namespace === '' ? $raw : $this->namespace . '\\' . $raw;
	}

	/**
	 * @param array{0: int, 1: string, 2: int} $token
	 */
	private function nameText(array $token): ?string
	{
		if ($token[0] === T_STRING) {
			return $token[1];
		}

		if (
			(defined('T_NAME_QUALIFIED') && $token[0] === T_NAME_QUALIFIED)
			|| (defined('T_NAME_FULLY_QUALIFIED') && $token[0] === T_NAME_FULLY_QUALIFIED)
			|| (defined('T_NAME_RELATIVE') && $token[0] === T_NAME_RELATIVE)
		) {
			return $token[1];
		}

		return null;
	}

	/** A call of a function by the name at $i: not a method, not a declaration, followed by `(`. */
	private function isFunctionCall(int $i): bool
	{
		$previous = $this->previous($i - 1);
		if (
			is_array($previous)
			&& (
				in_array($previous[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)
				|| (defined('T_NULLSAFE_OBJECT_OPERATOR') && $previous[0] === T_NULLSAFE_OBJECT_OPERATOR)
			)
		) {
			return false;
		}

		return ($this->tokens[$this->skip($i + 1)] ?? null) === '(';
	}

	/** A call by the name at $i, of a function or a method, not its declaration. */
	private function isCall(int $i): bool
	{
		$previous = $this->previous($i - 1);
		if (is_array($previous) && ($previous[0] === T_FUNCTION || $previous[0] === T_NEW)) {
			return false;
		}

		return ($this->tokens[$this->skip($i + 1)] ?? null) === '(';
	}

	private function hasModifier(int $i, int $modifier): bool
	{
		for ($k = $i; $k >= 0; $k--) {
			$token = $this->tokens[$k];
			if (!is_array($token)) {
				return false;
			}

			if ($token[0] === $modifier) {
				return true;
			}

			if (
				!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_FINAL, T_ABSTRACT], true)
				&& !(defined('T_READONLY') && $token[0] === T_READONLY)
			) {
				return false;
			}
		}

		return false; // @codeCoverageIgnore a file's first token is no modifier, the loop returns at it
	}

	/** `new #[Attribute] class`: the attributes stand between `new` and `class`. */
	private function newBeforeAttributes(int $i): bool
	{
		for ($k = $i; $k >= 0; $k--) {
			$token = $this->tokens[$k];
			if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			if ($token !== ']') {
				return false;
			}

			$depth = 0;
			for (; $k >= 0; $k--) {
				$inner = $this->tokens[$k];
				if ($inner === ']') {
					$depth++;
				} elseif ($inner === '[') {
					$depth--;
				} elseif (is_array($inner) && $inner[0] === T_ATTRIBUTE) {
					$depth--;
					if ($depth === 0) {
						break;
					}
				}
			}

			$before = $this->previous($k - 1);
			if (is_array($before) && $before[0] === T_NEW) {
				return true;
			}
		}

		return false;
	}

	private function skip(int $j): int
	{
		while ($j < $this->count) {
			$token = $this->tokens[$j];
			if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				return $j;
			}

			$j++;
		}

		return $j;
	}

	/** The last meaningful token index in [$from, $start]. */
	private function last(int $from, int $start): int
	{
		for ($k = $from; $k > $start; $k--) {
			$token = $this->tokens[$k];
			if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				return $k;
			}
		}

		return $start;
	}

	/**
	 * @return array{0: int, 1: string, 2: int}|string|null
	 */
	private function previous(int $start)
	{
		for ($k = $start; $k >= 0; $k--) {
			$token = $this->tokens[$k];
			if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			return $token;
		}

		return null;
	}

}
