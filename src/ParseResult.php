<?php

declare(strict_types=1);

namespace TBela\CSS;

/**
 * the result of parse(): `ast`, `arena`, `errors`, `stats` and, with the css modules, `mapping`,
 * `cssModuleVariables`, `importMapping`
 *
 * @property-read int $ast the stylesheet
 * @property-read AstArena $arena the arena of the stylesheet
 * @property-read array $errors
 * @property-read array $stats
 */
final class ParseResult implements \JsonSerializable
{
    use Wasm\Entries;
}
