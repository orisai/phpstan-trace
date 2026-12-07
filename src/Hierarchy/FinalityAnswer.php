<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Hierarchy;

use function sprintf;

// Whether no other code can replace a class (no subclass), a method of it (no override) or a constant of it (no
// redeclaration): by the `final` keyword, or in a closed project because no scanned file declares a subclass (overriding
// the method, redeclaring the constant) and, when test doubles count, none doubles it.
final class FinalityAnswer
{

	// Final by the language: the `final` keyword, a private method or constant, an enum, an anonymous class.
	public const KEYWORD = 'keyword';

	// Closed project, no subclass (overriding the method) and no test double.
	public const CLOSED = 'closed';

	// Closed project, no production subclass (overriding the method); test doubles exist and are not counted.
	public const CLOSED_TESTS_UNCOUNTED = 'closedTestsUncounted';

	public const OPEN = 'open';

	// Why an answer is open.
	public const LIBRARY = 'library';

	public const NOT_SCANNED = 'notScanned';

	public const NOT_A_CLASS = 'notAClass';

	public const INCOMPLETE = 'incomplete';

	public const EXTENDED = 'extended';

	public const DOUBLED = 'doubled';

	public const UNKNOWN_DOUBLES = 'unknownDoubles';

	/** @var self::KEYWORD|self::CLOSED|self::CLOSED_TESTS_UNCOUNTED|self::OPEN */
	private string $kind;

	private ?string $reason;

	private string $class;

	private ?string $method;

	private ?string $constant;

	private bool $interface;

	/**
	 * @param self::KEYWORD|self::CLOSED|self::CLOSED_TESTS_UNCOUNTED|self::OPEN $kind
	 */
	public function __construct(
		string $kind,
		?string $reason,
		string $class,
		?string $method,
		?string $constant = null,
		bool $interface = false
	)
	{
		$this->kind = $kind;
		$this->reason = $reason;
		$this->class = $class;
		$this->method = $method;
		$this->constant = $constant;
		$this->interface = $interface;
	}

	/**
	 * @return self::KEYWORD|self::CLOSED|self::CLOSED_TESTS_UNCOUNTED|self::OPEN
	 */
	public function getKind(): string
	{
		return $this->kind;
	}

	public function getReason(): ?string
	{
		return $this->reason;
	}

	public function isFinal(): bool
	{
		return $this->kind !== self::OPEN;
	}

	// Final only by the closed-project reasoning, which a certain finding resting on it states in its tip.
	public function isWidened(): bool
	{
		return $this->kind === self::CLOSED || $this->kind === self::CLOSED_TESTS_UNCOUNTED;
	}

	// The tip of a certain finding resting on this answer; null when the language alone decides.
	public function getTip(): ?string
	{
		if (!$this->isWidened()) {
			return null;
		}

		if ($this->interface) {
			$tip = sprintf('Closed project: no class implements %s.', $this->class);
		} elseif ($this->constant !== null) {
			$tip = sprintf('Closed project: no subclass of %s redeclares %s.', $this->class, $this->constant);
		} elseif ($this->method !== null) {
			$tip = sprintf('Closed project: no subclass of %s overrides %s().', $this->class, $this->method);
		} else {
			$tip = sprintf('Closed project: no class extends %s.', $this->class);
		}

		return $this->kind === self::CLOSED_TESTS_UNCOUNTED ? $tip . ' Its test doubles are not counted.' : $tip;
	}

}
