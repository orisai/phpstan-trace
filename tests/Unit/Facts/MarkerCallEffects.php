<?php declare(strict_types = 1);

namespace Tests\OriPhpstan\Trace\Unit\Facts;

use OriPhpstan\Trace\Facts\Call;
use OriPhpstan\Trace\Facts\CallEffect;
use OriPhpstan\Trace\Facts\CallEffects;
use OriPhpstan\Trace\Facts\VariableEffects;
use function preg_match;

/** The fixtures' domain: the markers `atN()` and every constructor modify nothing; methods by name as given. */
final class MarkerCallEffects implements CallEffects
{

	/** @var array<string, CallEffect> */
	private array $methods;

	/**
	 * @param array<string, CallEffect> $methods
	 */
	public function __construct(array $methods = [])
	{
		$this->methods = $methods;
	}

	public function effectOf(Call $call, VariableEffects $body): ?CallEffect
	{
		$name = $call->getName();
		if (
			$call->getKind() === Call::NEW
			|| (
				$call->getKind() === Call::FUNCTION
				&& $name !== null
				&& preg_match('~^at\d+$~', $name) === 1
			)
		) {
			return CallEffect::pure()->because('marker');
		}

		return $name !== null ? $this->methods[$name] ?? null : null;
	}

	public function fingerprint(): string
	{
		return 'markers';
	}

}
