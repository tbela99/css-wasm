<?php

declare(strict_types=1);

namespace TBela\CSS;

/**
 * the result of render(): `code`, `errors`, `stats` and `map` (a SourceMap when the source map is enabled)
 *
 * @property-read string $code
 * @property-read array $errors
 * @property-read array $stats
 * @property-read SourceMap|null $map
 */
final class RenderResult implements \JsonSerializable
{
    use Wasm\Entries;
}
