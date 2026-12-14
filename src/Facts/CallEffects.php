<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * What a domain (or a body model) knows a call of a body does to objects, asked once per call by
 * Assumptions::withCallEffects(); null when it knows nothing of the call (the core's defaults apply). The fingerprint
 * names what the answers depend on beyond the call's syntax and is part of the assumptions' digest.
 */
interface CallEffects
{

	public function effectOf(Call $call, VariableEffects $body): ?CallEffect;

	public function fingerprint(): string;

}
