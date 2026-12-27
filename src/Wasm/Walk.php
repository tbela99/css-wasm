<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

use Closure;
use TBela\CSS\AstArena;
use TBela\CSS\AstArenaNode;
use TBela\CSS\Walker;
use TBela\CSS\WalkerEvent;

/**
 * the walks of the arenas: the options of AstArena::walk() and AstArena::walkValues(), read into a Walker. The walk
 * itself is in Walker: the port of bindings/ast/walk.js
 *
 * @internal
 */
final class Walk
{
    /** @var ?Closure(array): Walker a walker with its settings: the constructor of Walker is private */
    private static ?Closure $create = null;
    /** @var ?Closure(AstArena): array the current columns of an arena, for the walkers: valid at the current epoch */
    private static ?Closure $columns = null;

    /** the iterator of AstArena::walk() */
    public static function nodes(AstArena $arena, int $node, mixed $filter, bool $reverse): Walker
    {
        $options = self::options($filter);
        $settings = ['stack' => [$node], 'reverse' => $reverse];

        if ($options === null) {
            $settings['filter'] = self::callable($filter);
        } else {
            $settings['filter'] = self::callable($options['filter'] ?? null);
            $settings['reverse'] = (bool) ($options['reverse'] ?? false);
            $settings['children'] = (bool) ($options['children'] ?? true);
            $settings['attributes'] = (bool) ($options['attributes'] ?? false);
        }

        return self::walker($arena, $settings);
    }

    /** the iterator of AstArena::walkValues() */
    public static function values(AstArena $arena, int|AstArenaNode|array $tokens, mixed $filter, bool $reverse): Walker
    {
        $options = self::options($filter);
        $type = $options['type'] ?? null;
        $settings = ['values' => true, 'reverse' => $reverse];

        if (is_array($tokens)) {
            $ids = array_map(fn (mixed $token): int => $token instanceof AstArenaNode ? $token->getId() : (int) $token, array_values($tokens));
            $settings['stack'] = $reverse ? $ids : array_reverse($ids);
        } else {
            $settings['root'] = $tokens instanceof AstArenaNode ? $tokens->getId() : $tokens;
        }

        $settings['filter'] = self::callable($options === null ? $filter : $options['fn'] ?? null);

        if (($typeFilter = self::callable($type)) !== null) {
            $settings['typeFilter'] = $typeFilter;
        } elseif ($type !== null) {
            $settings['types'] = array_map(intval(...), (array) $type);
        }

        $settings['events'] = (int) ($options['event'] ?? WalkerEvent::Enter);

        return self::walker($arena, $settings);
    }

    /** the options of a walk: an array that is not a callable */
    private static function options(mixed $filter): ?array
    {
        return is_array($filter) && !is_callable($filter) ? $filter : null;
    }

    private static function callable(mixed $filter): ?Closure
    {
        return is_callable($filter) ? Closure::fromCallable($filter) : null;
    }

    /** the columns of an arena read by the walkers: dataTypes, nextSibling, previousSibling, firstToken, lastToken, firstChild, lastChild, flags */
    public static function columns(): Closure
    {
        return self::$columns ??= Closure::bind(static function (AstArena $arena): array {
            if ($arena->seen !== $arena->epoch) {
                $arena->sync();
            }

            return $arena->walkerCells;
        }, null, AstArena::class);
    }

    private static function walker(AstArena $arena, array $settings): Walker
    {
        self::$create ??= Closure::bind(static function (AstArena $arena, array $settings): Walker {
            $walker = new Walker();
            $walker->arena = $arena;
            // the walker sees the calls of the module without a call
            $walker->epoch = &Runtime::get()->epochReference();
            $walker->columns = Walk::columns();

            foreach ($settings as $name => $value) {
                $walker->$name = $value;
            }

            return $walker;
        }, null, Walker::class);

        return (self::$create)($arena, $settings);
    }
}
