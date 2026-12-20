<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

use FFI\CData;
use Generator;
use ReflectionClass;
use TBela\CSS\AstArena;
use TBela\CSS\AstArenaNode;
use TBela\CSS\EnumAstNodeStatus;
use TBela\CSS\EnumToken;
use TBela\CSS\Walker;
use TBela\CSS\WalkerEvent;
use TBela\CSS\WalkerOptionEnum;

/**
 * the walks of the arenas: the port of bindings/ast/walk.js. They read the columns in the memory of the module, the module
 * is not called for the nodes or for the filters. The children of a node are read when the next node is requested: the node
 * may be modified by the caller
 *
 * @internal
 */
final class Walk
{
    /** the columns read by the walks: dataTypes, nextSibling, previousSibling, firstToken, firstChild, lastChild, flags */
    private const COLUMNS = [0, 2, 3, 4, 6, 7, 12];

    private Runtime $runtime;
    private int $epoch = -1;
    private CData $types;
    private CData $next;
    private CData $previous;
    private CData $firstToken;
    private CData $firstChild;
    private CData $lastChild;
    private CData $flags;

    private function __construct(private AstArena $arena, private bool $reverse)
    {
        $this->runtime = Runtime::get();
    }

    /** the iterator of AstArena::walk() */
    public static function nodes(AstArena $arena, int $node, mixed $filter, bool $reverse): Walker
    {
        $options = self::options($filter);

        if ($options !== null) {
            $filter = $options['filter'] ?? null;
            $reverse = (bool) ($options['reverse'] ?? false);
        }

        return self::walker((new self($arena, $reverse))->walkNodes($node, self::callable($filter), (bool) ($options['children'] ?? true), (bool) ($options['attributes'] ?? false)));
    }

    /** the iterator of AstArena::walkValues() */
    public static function values(AstArena $arena, int|AstArenaNode|array $tokens, mixed $filter, bool $reverse): Walker
    {
        $options = self::options($filter);
        $type = $options['type'] ?? null;
        $tokens = is_array($tokens) ? self::ids($tokens) : self::id($tokens);

        return self::walker((new self($arena, $reverse))->walkValues(
            $tokens,
            self::callable($options === null ? $filter : $options['fn'] ?? null),
            self::callable($type) ?? ($type === null ? null : array_map(intval(...), (array) $type)),
            (int) ($options['event'] ?? WalkerEvent::Enter),
        ));
    }

    /** the options of a walk: an array that is not a callable */
    private static function options(mixed $filter): ?array
    {
        return is_array($filter) && !is_callable($filter) ? $filter : null;
    }

    private static function callable(mixed $filter): ?callable
    {
        return is_callable($filter) ? $filter : null;
    }

    private static function id(mixed $node): int
    {
        return $node instanceof AstArenaNode ? $node->getId() : (int) $node;
    }

    /** @return list<int> */
    private static function ids(array $nodes): array
    {
        return array_map(self::id(...), array_values($nodes));
    }

    private static function walker(Generator $nodes): Walker
    {
        $walker = (new ReflectionClass(Walker::class))->newInstanceWithoutConstructor();
        (function () use ($nodes): void {
            $this->nodes = $nodes;
        })->call($walker);

        return $walker;
    }

    /** the columns are read again after a call of the module: the memory may have moved */
    private function refresh(): void
    {
        if ($this->epoch !== $this->runtime->epoch()) {
            [$this->types, $this->next, $this->previous, $this->firstToken, $this->firstChild, $this->lastChild, $this->flags] = $this->runtime->columns($this->arena, self::COLUMNS);
            $this->epoch = $this->runtime->epoch();
        }
    }

    private function walkNodes(int $node, ?callable $filter, bool $children, bool $attributes): Generator
    {
        $arena = $this->arena;
        $stack = [$node];

        while ($stack !== []) {
            $node = array_pop($stack);
            $option = $filter === null ? 0 : $filter($arena, $node);
            $option = is_int($option) ? $option : 0;

            if ($option & WalkerOptionEnum::Ignore) {
                continue;
            }

            if ($option & WalkerOptionEnum::Stop) {
                return;
            }

            // Children: the node is not returned, its children are walked
            if (!($option & WalkerOptionEnum::Children)) {
                yield $node;
            }

            if ($option & WalkerOptionEnum::IgnoreChildren) {
                continue;
            }

            $this->refresh();

            if ($attributes) {
                $this->push($stack, $node);
            }

            if ($children && $this->flags[$node] & EnumAstNodeStatus::HasChildren) {
                // pushed in reverse: they are popped in document order
                $sibling = $this->reverse ? $this->next : $this->previous;

                for ($child = $this->reverse ? $this->firstChild[$node] : $this->lastChild[$node]; $child !== 0; $child = $sibling[$child]) {
                    $stack[] = $child;
                }
            }
        }
    }

    /**
     * @param int|list<int> $tokens a node, or tokens
     * @param callable|list<int>|null $type the tokens given to the filter
     */
    private function walkValues(int|array $tokens, ?callable $filter, callable|array|null $type, int $events): Generator
    {
        $arena = $this->arena;
        $stack = [];

        if (is_int($tokens)) {
            $this->refresh();
            $this->push($stack, $tokens);
        } else {
            $stack = $this->reverse ? $tokens : array_reverse($tokens);
        }

        $types = is_array($type) && !is_callable($type) ? $type : null;
        $valid = function (int $token) use ($arena, $type, $types): bool {
            if ($type === null) {
                return true;
            }

            if ($types === null) {
                return (bool) $type($arena, $token);
            }

            $this->refresh();

            return in_array($this->types[$token], $types, true);
        };

        while ($stack !== []) {
            $token = array_pop($stack);
            $option = null;

            if ($filter !== null && $events & WalkerEvent::Enter && $valid($token)) {
                $option = $filter($arena, $token, WalkerEvent::Enter);

                if (is_int($option)) {
                    if ($option & WalkerOptionEnum::Stop) {
                        return;
                    }

                    if ($option & WalkerOptionEnum::Ignore) {
                        continue;
                    }
                } elseif (is_array($option)) {
                    array_push($stack, ...($this->reverse ? self::ids($option) : array_reverse(self::ids($option))));
                }
            }

            yield $token;

            if (!is_int($option) || !($option & WalkerOptionEnum::IgnoreChildren)) {
                $this->refresh();
                $this->push($stack, $token);
            }

            if ($filter !== null && $events & WalkerEvent::Leave && $valid($token)) {
                $option = $filter($arena, $token, WalkerEvent::Leave);

                if (is_array($option)) {
                    array_push($stack, ...($this->reverse ? self::ids($option) : array_reverse(self::ids($option))));
                }
            }
        }
    }

    /**
     * push the direct value tokens of a token: the token list, then the fields of a structured token, the first one last
     * (unless the walk is reversed)
     */
    private function push(array &$stack, int $value): void
    {
        $next = $this->next;
        $firstToken = $this->firstToken;
        $tokens = [];

        for ($token = $firstToken[$value]; $token !== 0; $token = $next[$token]) {
            $tokens[] = $token;
        }

        if (!($this->flags[$value] & EnumAstNodeStatus::HasChildren)) {
            for ($child = $this->firstChild[$value]; $child !== 0; $child = $next[$child]) {
                if ($this->types[$child] !== EnumToken::ListTokenType) {
                    $tokens[] = $child;
                    continue;
                }

                for ($token = $firstToken[$child]; $token !== 0; $token = $next[$token]) {
                    $tokens[] = $token;
                }
            }
        }

        if ($tokens !== []) {
            array_push($stack, ...($this->reverse ? $tokens : array_reverse($tokens)));
        }
    }
}
