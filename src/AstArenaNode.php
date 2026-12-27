<?php

declare(strict_types=1);

namespace TBela\CSS;

use Error;
use TBela\CSS\Wasm\Runtime;

/**
 * An object view of a node: its properties are read from and written to the arena
 *
 * @property int $typ
 * @property mixed $nam
 * @property mixed $sel
 * @property mixed $val
 * @property AstArenaNode[]|null $chi
 * @property AstArenaNode[]|null $tokens
 * @property mixed $unit
 * @property mixed $cal
 * @property mixed $attr
 * @property mixed $kin
 * @property mixed $sign
 * @property mixed $op
 * @property mixed $op1
 * @property mixed $op2
 * @property mixed $l
 * @property mixed $r
 * @property array{sta: int, end: int, srcId: int}|null $loc
 * @property int|null $state
 * @property array|null $errors
 * @property AstArenaNode|null $parent
 */
final class AstArenaNode implements \JsonSerializable
{
    /** the properties of a node view */
    private const PROPERTIES = [
        'typ', 'nam', 'sel', 'val', 'chi', 'tokens', 'unit', 'cal', 'attr', 'kin', 'sign', 'op', 'op1', 'op2', 'l', 'r', 'loc',
        'state', 'errors', 'parent',
    ];

    /**
     * @param AstArena $arena
     * @param int $id
     */
    /** @var ?\Closure(AstArena, int, bool): ?string the name or the selector of a node, see AstArena::nodeName() */
    private static ?\Closure $name = null;

    public function __construct(private readonly AstArena $arena, private readonly int $id)
    {
    }

    /** the arena of the node */
    public function getArena(): AstArena
    {
        return $this->arena;
    }

    /** the id of the node in its arena */
    public function getId(): int
    {
        return $this->id;
    }

    /** the plain object of the node */
    public function toJson(): array
    {
        return Runtime::get()->direct('toPlainObject', $this->arena, $this->id);
    }

    public function jsonSerialize(): mixed
    {
        return $this->toJson();
    }

    public function __get(string $name): mixed
    {
        if ($name === 'typ') {
            return $this->arena->getType($this->id);
        }

        // the name and the selector: the columns and the strings of the arena, without a call
        if ($name === 'nam' || $name === 'sel') {
            self::$name ??= \Closure::bind(static fn (AstArena $arena, int $id, bool $selector): ?string => $arena->nodeName($id, $selector), null, AstArena::class);

            return (self::$name)($this->arena, $this->id, $name === 'sel');
        }

        if (!in_array($name, self::PROPERTIES, true)) {
            throw new Error("Undefined property: TBela\\CSS\\AstArenaNode::\$$name");
        }

        return Runtime::get()->direct("nodeGet.$name", $this->arena, $this->id);
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'typ') {
            $this->arena->setType($this->id, is_int($value) ? $value : 0);

            return;
        }

        if (!in_array($name, self::PROPERTIES, true)) {
            throw new Error("Cannot create property TBela\\CSS\\AstArenaNode::\$$name");
        }

        Runtime::get()->call('a.nodeSet', $this->arena, $this->id, $name, $value);
    }

    public function __isset(string $name): bool
    {
        if ($name === 'typ') {
            return true;
        }

        return in_array($name, self::PROPERTIES, true) && Runtime::get()->direct("nodeGet.$name", $this->arena, $this->id) !== null;
    }

    public function __debugInfo(): array
    {
        return $this->toJson();
    }
}
