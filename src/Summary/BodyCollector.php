<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Summary;

/**
 * A pass an extension runs over a body's summary: MethodSummaries runs it once per body and keeps what it collects
 * beside the summary (MethodSummaries::collected()).
 *
 * @template T of array<mixed>
 */
interface BodyCollector
{

	/** Names what the collector collects: one result per body and id. */
	public function id(): string;

	/**
	 * @return T
	 */
	public function collect(MethodSummary $summary): array;

}
