<?php declare(strict_types = 1);

namespace OriPhpstan\Trace\Includes;

/**
 * What an outside party knows of an include site: the files it may run and the locals of the including scope they may
 * reach. A service tagged orisai.trace.includeResolver; the first one answering a site decides.
 */
interface IncludeResolver
{

	/**
	 * Must not rest on a plain comment or a line number, of the including file or a target: a kept answer outlives an
	 * edit of those.
	 */
	public function resolve(IncludeSite $site): ?IncludeAnswer;

	/**
	 * What the answers depend on besides the files they name (the resolver's code and configuration), constant for a
	 * run: it salts every store and the result cache.
	 */
	public function fingerprint(): string;

}
