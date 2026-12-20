<?php

declare(strict_types=1);

namespace TBela\CSS;

/**
 * the result of transform(): the render result (`code`, `errors`, `stats`, `map`), the `ast` and its `arena`
 * and, with the css modules, `mapping`, `cssModuleVariables`, `importMapping`, `revMapping`
 *
 * @property-read string $code
 * @property-read array $errors
 * @property-read array $stats
 * @property-read SourceMap|null $map
 * @property-read int $ast
 * @property-read AstArena $arena
 */
final class TransformResult implements \JsonSerializable
{
    use Wasm\Entries;
}
