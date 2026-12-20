<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

/**
 * the undefined value of javascript: an argument that is not given
 *
 * @internal
 */
final class Undefined
{
    private static ?self $value = null;

    public static function value(): self
    {
        return self::$value ??= new self();
    }
}
