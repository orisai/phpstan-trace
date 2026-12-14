<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * A walk of a body ScopePass::stage() ran: what it fed, held apart from the facts until the caller keeps it; kept, it
 * joins the body's scope tier and, for a trait method, makes the tier of the class it was walked for.
 */
final class ScopeStage
{

	/** @var list<array{VariableEffects, ScopeFacts}> */
	private array $staged;

	private string $context;

	/** @var list<string> */
	private array $dependencies;

	private VariableEffects $facts;

	private bool $kept = false;

	/**
	 * @param list<array{VariableEffects, ScopeFacts}> $staged
	 * @param list<string> $dependencies
	 *
	 * @internal
	 */
	public function __construct(array $staged, string $context, array $dependencies, VariableEffects $facts)
	{
		$this->staged = $staged;
		$this->context = $context;
		$this->dependencies = $dependencies;
		$this->facts = $facts;
	}

	/**
	 * The files the walk depended on besides the body's own.
	 *
	 * @return list<string>
	 */
	public function dependencies(): array
	{
		return $this->dependencies;
	}

	/**
	 * Feeds the body and the closures it declares what the walk fed and completes them in the context: the files the
	 * walks completing the body depended on.
	 *
	 * @return list<string>
	 */
	public function keep(): array
	{
		if (!$this->kept && $this->staged !== []) {
			foreach ($this->staged as [$body, $scope]) {
				$main = $body->scope();
				$view = $main->ofContext($this->context);
				foreach ($view === $main ? [$main] : [$main, $view] as $kept) {
					$kept->adopt($scope);
					$kept->complete($this->context);
					$kept->dependOn($this->dependencies);
				}
			}
		}

		$this->kept = true;

		return $this->facts->scope()->dependencies();
	}

}
