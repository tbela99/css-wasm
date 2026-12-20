<?php

declare(strict_types=1);

namespace TBela\CSS;

use Generator;

/** the iterator of a walk: AstArena::walk() and AstArena::walkValues() */
final class Walker implements \Iterator
{
    private ?int $current = null;
    private int $key = -1;
    private bool $started = false;
    /** the nodes, null when the walk is finished */
    private ?Generator $nodes;

    private function __construct()
    {
    }

    public function current(): mixed
    {
        $this->start();

        return $this->current;
    }

    public function key(): int
    {
        $this->start();

        return $this->key;
    }

    public function next(): void
    {
        $this->start();
        $this->advance();
    }

    /** a walk is not restarted: rewind() is allowed before the first value only */
    public function rewind(): void
    {
        if ($this->started && $this->key > 0) {
            throw new \Exception('a walk cannot be rewound');
        }

        $this->start();
    }

    public function valid(): bool
    {
        $this->start();

        return $this->current !== null;
    }

    private function start(): void
    {
        if (!$this->started) {
            $this->advance();
        }
    }

    /** the next node. an exception thrown by the filter ends the walk */
    private function advance(): void
    {
        $nodes = $this->nodes;
        // the walk is taken while it runs: the filter may read the walker
        $this->nodes = null;
        $this->current = null;

        if ($nodes === null) {
            $this->started = true;

            return;
        }

        if ($this->started) {
            $nodes->next();
        }

        $this->started = true;

        // the first value is computed by valid()
        if ($nodes->valid()) {
            $this->current = $nodes->current();
            $this->key++;
            $this->nodes = $nodes;
        }
    }
}
