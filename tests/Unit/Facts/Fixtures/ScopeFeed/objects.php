<?php declare(strict_types = 1);

namespace ScopeFeedObjects;

/** @immutable */
final class Url
{

	/** @var string */
	public $host = '';

	public function withHost(string $host): static
	{
		$copy = clone $this;
		$copy->host = $host;

		return $copy;
	}

}

final class MutableUrl
{

	public string $host = '';

	/**
	 * @return $this
	 */
	public function setHost(string $host): self
	{
		$this->host = $host;

		return $this;
	}

}

final class Box
{

	public ?object $item = null;

	public function __clone()
	{
	}

}

final class Plain
{

	public ?object $item = null;

}

function objects(Url $url, MutableUrl $mutable, object $x): void
{
	$copy = $url->withHost('a');
	$url->withHost('b');
	$same = $mutable->setHost('a');
	$plain = new Plain();
	$plain->item = $x;
	$plainCopy = clone $plain;
	$box = new Box();
	$box->item = $x;
	$boxCopy = clone $box;
	dumpObjects($copy, $same, $plainCopy->item, $boxCopy->item);
}
