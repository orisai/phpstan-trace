<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * The construct a fact comes from; where it is not certain, the construct is why. The detail names the variant: the
 * operator, the called function, the kind of call or include, `&` and `...` of a parameter.
 */
final class Reason
{

	public const VALUE = 'value';

	public const ISSET = 'isset';

	public const EMPTY = 'empty';

	public const COALESCE = 'coalesce';

	public const ASSIGN = 'assign';

	public const ASSIGN_OPERATOR = 'assignOperator';

	public const INCREMENT = 'increment';

	public const LIST = 'list';

	public const FOREACH = 'foreach';

	public const CATCH = 'catch';

	public const REFERENCE = 'reference';

	public const REFERENCED = 'referenced';

	public const UNSET = 'unset';

	public const PARAMETER = 'parameter';

	public const CLOSURE_USE = 'closureUse';

	public const ARROW_FUNCTION = 'arrowFunction';

	public const GLOBAL = 'global';

	public const STATIC = 'static';

	public const BY_REFERENCE = 'byReference';

	public const SCOPE_BY_NAME = 'scopeByName';

	public const INCLUDE = 'include';

	public const EVAL = 'eval';

	public const ASSERT = 'assert';

	public const CALL_USER_FUNC = 'callUserFunc';

	public const FUNC_GET_ARGS = 'funcGetArgs';

	public const CLONE_WITH = 'cloneWith';

	public const GLOBALS = 'globals';

	public const VAR_TAG = 'varTag';

	private string $kind;

	private string $detail;

	public function __construct(string $kind, string $detail = '')
	{
		$this->kind = $kind;
		$this->detail = $detail;
	}

	public function getKind(): string
	{
		return $this->kind;
	}

	public function getDetail(): string
	{
		return $this->detail;
	}

	public function is(string $kind, ?string $detail = null): bool
	{
		return $this->kind === $kind && ($detail === null || $this->detail === $detail);
	}

}
