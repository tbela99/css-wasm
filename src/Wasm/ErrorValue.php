<?php

declare(strict_types=1);

namespace TBela\CSS\Wasm;

/**
 * an error returned by the module
 *
 * @internal
 */
final class ErrorValue
{
    public function __construct(public readonly string $message)
    {
    }
}
