<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * What a domain (or a body model) knows a call of a body does to objects, asked once per call by
 * Assumptions::withCallEffects().
 */
interface CallEffects
{

	/**
	 * @return CallEffect|null null when nothing is known of the call: the core's defaults apply
	 */
	public function effectOf(Call $call, VariableEffects $body): ?CallEffect;

	/** What the answers depend on beyond the call's syntax, part of the assumptions' digest. */
	public function fingerprint(): string;

}
