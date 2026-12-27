<?php

declare(strict_types=1);

namespace TBela\CSS;

use Closure;
use FFI\CData;
use Throwable;

/**
 * the iterator of a walk: AstArena::walk() and AstArena::walkValues(), the port of bindings/ast/walk.js.
 *
 * The walk reads the columns of the arena in the memory of the module and follows their linked lists by id: the module
 * is not called for the nodes, and no method is called for a node but the filter. The columns are the views of the arena
 * (the columns parameter of walk.js), asked again when the module was called (the epoch of the runtime changed): the
 * memory may have moved, the arena may have grown. The
 * children of a node are read when the next node is requested: the node may be modified by the caller
 */
final class Walker implements \Iterator
{
    private ?int $current = null;
    private int $key = -1;
    private bool $started = false;
    /** the walk is running: the filter may read the walker */
    private bool $running = false;
    private bool $done = false;

    // ---- the walk, set by Wasm\Walk

    private AstArena $arena;
    /** a walk of the values (walkValues()), or of the nodes (walk()) */
    private bool $values = false;
    /** @var list<int> the ids to visit, the next one last */
    private array $stack = [];
    /** the node or the token whose values are walked: they are read by the first step */
    private int $root = 0;
    private ?Closure $filter = null;
    private bool $reverse = false;
    private bool $children = true;
    private bool $attributes = false;
    /** the type filter of walkValues(): a function, or the types */
    private ?Closure $typeFilter = null;
    /** @var ?list<int> */
    private ?array $types = null;
    private int $events = WalkerEvent::Enter;
    /** the epoch of the runtime, by reference */
    private int $epoch = 0;
    /** @var Closure(AstArena): array the current columns of the arena: the views of the arena (the columns of walk.js) */
    private Closure $columns;

    // ---- the state of the walk

    /** the id returned by the last step: its children are pushed by the next step */
    private int $last = 0;
    private mixed $option = null;
    /** the epoch of the columns */
    private int $seen = -1;
    private CData $dataTypes;
    private CData $next;
    private CData $previous;
    private CData $firstToken;
    private CData $lastToken;
    private CData $firstChild;
    private CData $lastChild;
    private CData $flags;

    private function __construct()
    {
    }

    public function current(): mixed
    {
        if (!$this->started) {
            $this->advance();
        }

        return $this->current;
    }

    public function key(): int
    {
        if (!$this->started) {
            $this->advance();
        }

        return $this->key;
    }

    public function next(): void
    {
        if (!$this->started) {
            $this->advance();
        }

        $this->advance();
    }

    public function rewind(): void
    {
        if ($this->started && $this->key > 0) {
            throw new \Exception('a walk cannot be rewound');
        }

        if (!$this->started) {
            $this->advance();
        }
    }

    public function valid(): bool
    {
        if (!$this->started) {
            $this->advance();
        }

        return $this->current !== null;
    }

    /**
     * the next id: one step of the walk, inline. The ids are popped from the stack, the children and the tokens are pushed
     * by following the linked lists of the columns: from the last one, so that they are popped in document order (unless
     * the walk is reversed). The structured tokens have fields: their children, the tokens of a list field
     */
    private function advance(): void
    {
        $this->started = true;
        $this->current = null;

        // a step requested by the filter of this walk ends: the walk returns its node when the filter returns
        if ($this->running || $this->done) {
            return;
        }

        $this->running = true;
        $arena = $this->arena;
        $filter = $this->filter;
        $stack = &$this->stack;
        $id = 0;

        try {
            if (!$this->values) {
                // ---- walk(): the nodes
                $node = $this->last;
                $option = $this->option;
                $this->last = 0;

                while (true) {
                    // the children of the previous node, or of a node whose children are walked without it (Children)
                    if ($node !== 0 && !(is_int($option) && $option & WalkerOptionEnum::IgnoreChildren)) {
                        if ($this->seen !== $this->epoch) {
                            $this->refresh();
                        }

                        $flags = $this->flags[$node];

                        if ($this->attributes) {
                            $this->pushValues($node, $flags);
                        }

                        if ($this->children && $flags & EnumAstNodeStatus::HasChildren) {
                            if ($this->reverse) {
                                $next = $this->next;

                                for ($child = $this->firstChild[$node]; $child !== 0; $child = $next[$child]) {
                                    $stack[] = $child;
                                }
                            } else {
                                $previous = $this->previous;

                                for ($child = $this->lastChild[$node]; $child !== 0; $child = $previous[$child]) {
                                    $stack[] = $child;
                                }
                            }
                        }
                    }

                    if ($stack === []) {
                        break;
                    }

                    $node = array_pop($stack);
                    $option = null;

                    if ($filter !== null) {
                        $option = $filter($arena, $node);

                        if (is_int($option)) {
                            if ($option & WalkerOptionEnum::Ignore) {
                                $node = 0;
                                continue;
                            }

                            if ($option & WalkerOptionEnum::Stop) {
                                break;
                            }

                            // the node is not returned, its children are walked
                            if ($option & WalkerOptionEnum::Children) {
                                continue;
                            }
                        }
                    }

                    $id = $this->last = $node;
                    $this->option = $option;
                    break;
                }
            } else {
                // ---- walkValues(): the tokens. the tokens of the root, or of the previous token then its leave event
                $value = $this->last;
                $option = $this->option;
                $leave = $value !== 0;
                $this->last = 0;

                if ($this->root !== 0) {
                    $value = $this->root;
                    $option = null;
                    $this->root = 0;
                }

                if ($value !== 0 && !(is_int($option) && $option & WalkerOptionEnum::IgnoreChildren)) {
                    if ($this->seen !== $this->epoch) {
                        $this->refresh();
                    }

                    if ($this->flags[$value] & EnumAstNodeStatus::HasChildren) {
                        // a node: its tokens
                        if ($this->reverse) {
                            $next = $this->next;

                            for ($token = $this->firstToken[$value]; $token !== 0; $token = $next[$token]) {
                                $stack[] = $token;
                            }
                        } else {
                            $previous = $this->previous;

                            for ($token = $this->lastToken[$value]; $token !== 0; $token = $previous[$token]) {
                                $stack[] = $token;
                            }
                        }
                    } elseif ($this->firstToken[$value] !== 0 || $this->firstChild[$value] !== 0) {
                        $this->pushValues($value, 0);
                    }
                }

                if ($leave && $filter !== null && $this->events & WalkerEvent::Leave && $this->accepts($value)) {
                    $option = $filter($arena, $value, WalkerEvent::Leave);

                    if (is_array($option)) {
                        $this->pushTokens($option);
                    }
                }

                while ($stack !== []) {
                    $token = array_pop($stack);
                    $option = null;

                    if ($filter !== null && $this->events & WalkerEvent::Enter && $this->accepts($token)) {
                        $option = $filter($arena, $token, WalkerEvent::Enter);

                        if (is_int($option)) {
                            if ($option & WalkerOptionEnum::Stop) {
                                break;
                            }

                            if ($option & WalkerOptionEnum::Ignore) {
                                continue;
                            }
                        } elseif (is_array($option)) {
                            $this->pushTokens($option);
                        }
                    }

                    $id = $this->last = $token;
                    $this->option = $option;
                    break;
                }
            }
        } catch (Throwable $error) {
            $this->running = false;
            $this->done = true;
            $this->stack = [];

            throw $error;
        }

        $this->running = false;

        if ($id === 0) {
            $this->done = true;
            $this->stack = [];

            return;
        }

        $this->current = $id;
        $this->key++;
    }

    /**
     * push the value tokens of a node or a token: its token list, then the fields of a structured token (its children,
     * the tokens of a list field). The columns are current. A token that has no token and no field is not pushed: the
     * step does not call this method for it
     */
    private function pushValues(int $value, int $flags): void
    {
        $fields = !($flags & EnumAstNodeStatus::HasChildren);
        $stack = &$this->stack;

        if ($this->reverse) {
            $next = $this->next;
            $firstToken = $this->firstToken;

            for ($token = $firstToken[$value]; $token !== 0; $token = $next[$token]) {
                $stack[] = $token;
            }

            if ($fields) {
                $dataTypes = $this->dataTypes;

                for ($child = $this->firstChild[$value]; $child !== 0; $child = $next[$child]) {
                    if ($dataTypes[$child] !== EnumToken::ListTokenType) {
                        $stack[] = $child;
                        continue;
                    }

                    for ($token = $firstToken[$child]; $token !== 0; $token = $next[$token]) {
                        $stack[] = $token;
                    }
                }
            }

            return;
        }

        $previous = $this->previous;
        $lastToken = $this->lastToken;

        if ($fields) {
            $dataTypes = $this->dataTypes;

            for ($child = $this->lastChild[$value]; $child !== 0; $child = $previous[$child]) {
                if ($dataTypes[$child] !== EnumToken::ListTokenType) {
                    $stack[] = $child;
                    continue;
                }

                for ($token = $lastToken[$child]; $token !== 0; $token = $previous[$token]) {
                    $stack[] = $token;
                }
            }
        }

        for ($token = $lastToken[$value]; $token !== 0; $token = $previous[$token]) {
            $stack[] = $token;
        }
    }

    /** push the tokens returned by a filter: they are visited next, in their order (unless the walk is reversed) */
    private function pushTokens(array $tokens): void
    {
        $ids = [];

        foreach ($tokens as $token) {
            $ids[] = $token instanceof AstArenaNode ? $token->getId() : (int) $token;
        }

        array_push($this->stack, ...($this->reverse ? $ids : array_reverse($ids)));
    }

    /** the filter of walkValues() is called for the token: its type */
    private function accepts(int $token): bool
    {
        if ($this->typeFilter !== null) {
            return (bool) ($this->typeFilter)($this->arena, $token);
        }

        if ($this->types === null) {
            return true;
        }

        if ($this->seen !== $this->epoch) {
            $this->refresh();
        }

        return in_array($this->dataTypes[$token], $this->types, true);
    }

    /** the columns of the arena again: the module was called */
    private function refresh(): void
    {
        [$this->dataTypes, $this->next, $this->previous, $this->firstToken, $this->lastToken, $this->firstChild, $this->lastChild, $this->flags] = ($this->columns)($this->arena);
        // the columns are the ones of the current epoch: reading them may call the module
        $this->seen = $this->epoch;
    }
}
