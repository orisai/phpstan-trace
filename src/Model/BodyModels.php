<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Model;

/**
 * Public API: models replacing the trace of method bodies, a service tagged orisai.trace.bodyModels; the trace runs the
 * model's method of the same name where it would enter a method the modelled class declares.
 */
interface BodyModels
{

	/**
	 * @return array<string, string> the modelled class => the PHP file declaring one class whose methods are the models,
	 *                               parsed, never loaded
	 */
	public function modelFiles(): array;

}
