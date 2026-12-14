<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Facts;

/**
 * A domain's description of the child a call creates and its receiver holds (`$form->addText('a')`): opaque to the
 * core, carried on the child's LocalObject; the key is part of the digest of the assumptions carrying it.
 */
interface CallPayload
{

	public function key(): string;

}
