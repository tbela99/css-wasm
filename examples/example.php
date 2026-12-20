<?php
/**
 * The API of the css_parser extension, run by the WebAssembly module: this script runs unchanged with the extension.
 *
 *     php bin/css-wasm-install           # once: the module, wasmtime and the compiled module
 *     php -d ffi.enable=1 examples/example.php
 */

declare(strict_types=1);

use TBela\CSS\AstArena;
use TBela\CSS\ColorType;
use TBela\CSS\EnumToken;
use TBela\CSS\Features;

use function TBela\CSS\convertColor;
use function TBela\CSS\okLabDistance;
use function TBela\CSS\parse;
use function TBela\CSS\parseString;
use function TBela\CSS\render;
use function TBela\CSS\renderValue;
use function TBela\CSS\transform;

// with Composer: require 'vendor/autoload.php'
require __DIR__ . '/../autoload.php';

echo extension_loaded('css_parser') ? "the css_parser extension\n\n" : "the WebAssembly module\n\n";

// ---- transform: parse, minify and render

$css = <<<'CSS'
@import url("https://tracker.example/font.css");
.card { color: #ff0000; width: calc(1px + max(2px, 3px)); background: light-dark(url(https://tracker.example/a.png), white) }
.card { margin: 0 0 0 0; & .title { color: rgb(255 0 0) } }
.empty {}
CSS;

$result = transform($css, [
    'beautify' => true,
    // the default features, and the nested rules are expanded
    'features' => Features::DEFAULT | Features::EXPAND_NESTING_RULES,
    // the visitors: the @import rules and the declarations that load a resource are removed
    'visitor' => [
        // @IMPORT and @\69mport are the same rule
        'AtRule' => fn (AstArena $arena, int $id): ?array => preg_match('/^import$|\\\\/i', $arena->getName($id)) ? [] : null,
        'Declaration' => function (AstArena $arena, int $id): ?array {
            // the tokens of the value, the arguments of the functions included
            foreach ($arena->walkValues($id) as $token) {
                // -webkit-image-set("image.png" 1x) and src("image.png") are functions that load a string. a name with an
                // escape (-webkit-image\2dset) is removed too
                if ($arena->getType($token) === EnumToken::FunctionTokenType && preg_match('/^(-\w+-image-set|src)$|\\\\/i', $arena->getValue($token))) {
                    return [];
                }

                if (in_array($arena->getType($token), [EnumToken::UrlFunctionTokenType, EnumToken::UrlTokenTokenType, EnumToken::BadUrlTokenType, EnumToken::ImageFunctionTokenType, EnumToken::ImageTokenType], true)) {
                    return [];
                }
            }

            return null;
        },
    ],
]);

echo $result->code, PHP_EOL, PHP_EOL;

foreach ($result->errors as $error) {
    echo 'error: ', $error['message'], PHP_EOL;
}

// the timings are numbers of milliseconds
printf("parsed, minified and rendered in %.2f ms\n\n", $result->stats['total']);

// ---- the AST: an arena of nodes

$parsed = parse('.a { color: red } .b { margin: 0 }');
$arena = $parsed->arena;

// the ids of the nodes of the tree
foreach ($arena->walk($parsed->ast) as $node) {
    if ($arena->getType($node) === EnumToken::RuleNodeType) {
        echo 'rule: ', $arena->getSelector($node), PHP_EOL;
    }
}

// an object view of a node: its properties are read from and written to the arena
$declaration = $arena->toObject($arena->find($parsed->ast, fn (AstArena $arena, int $id): bool => $arena->getType($id) === EnumToken::DeclarationNodeType));
$declaration->nam = 'background-color';

echo render($arena, $parsed->ast)->code, PHP_EOL, PHP_EOL;

// ---- colors

$value = parseString(null, 'red orangered');
// the tokens: red, a whitespace, orangered
[$red, , $orangered] = $value['tokens'];

// the converted color is rendered as it is: 'convertColor' => false
foreach (['oklch' => ColorType::OKLCH, 'rec2100-pq' => ColorType::REC2100_PQ] as $name => $type) {
    echo "red in $name: ", renderValue($value['arena'], convertColor($value['arena'], $red, $type), ['convertColor' => false]), PHP_EOL;
}

printf("distance between red and orangered in the okLab space: %.4f\n", okLabDistance($value['arena'], $red, $orangered));
