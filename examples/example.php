<?php
/**
 * The stylesheets of a site, from the sources to the page. The API is the one of the css_parser extension: this script
 * runs unchanged with the extension.
 *
 *     php bin/css-wasm-install           # once: the module, wasmtime and the compiled module
 *     php -d ffi.enable=1 examples/example.php
 */

declare(strict_types=1);

use TBela\CSS\AstArena;
use TBela\CSS\ColorType;
use TBela\CSS\EnumToken;
use TBela\CSS\Features;

use function TBela\CSS\bundle;
use function TBela\CSS\convertColor;
use function TBela\CSS\parse;
use function TBela\CSS\render;
use function TBela\CSS\renderValue;
use function TBela\CSS\transform;

// with Composer: require 'vendor/autoload.php'
require __DIR__ . '/../autoload.php';

echo extension_loaded('css_parser') ? "the css_parser extension\n\n" : "the WebAssembly module\n\n";

// ---- bundle: the @import rules are inlined, the css is minified, the nested rules are expanded for the older browsers

// the files are in this array to keep the example in one file: without the load option, they are read from the disk
$files = [
    'app.css' => <<<'CSS'
@import "theme.css";
.hero { background: url("/img/hero.jpg") center / cover; padding: 16px 16px 16px 16px }
.card {
    color: var(--brand);
    & .title { font-weight: bold }
    &:hover { color: rgb(0 0 0 / 50%) }
}
.unused {}
CSS,
    'theme.css' => ':root { --brand: #663399; --accent: #ff4500; --gap: 16px }',
];

$result = bundle('app.css', [
    'beautify' => true,
    'features' => Features::DEFAULT | Features::EXPAND_NESTING_RULES,
    'load' => fn (string|array $url): string => $files[basename(is_array($url) ? $url['absolute'] : $url)],
    // the images are served by a CDN: the visitor is called with every url() of the stylesheet
    'visitor' => [
        'UrlFunctionTokenType' => function (AstArena $arena, int $id): void {
            foreach ($arena->tokens($id) as $token) {
                $value = $arena->getValue($token);
                $quote = $value[0] ?? '';

                // the url is a string with its quotes, or is not quoted
                if (($quote === '"' || $quote === "'") && strlen($value) > 1 && $value[-1] === $quote) {
                    $url = substr($value, 1, -1);
                } else {
                    $url = $value;
                    $quote = '';
                }

                if (str_starts_with($url, '/img/')) {
                    $arena->setValueString($token, $quote . 'https://cdn.example.com' . $url . $quote);
                }
            }
        },
    ],
]);

echo "== bundle\n", $result->code, "\n\n";

// ---- validation: the invalid declarations are reported with their location, and dropped ('lenient' => false)

$css = <<<'CSS'
.a {
    color: red;
    width: 10xp;
    margin: 1px 2px
}
CSS;

$result = transform($css, ['validation' => true, 'lenient' => false]);

echo "== validation\n", $result->code, PHP_EOL;

foreach ($result->errors as $error) {
    // the location is [source, line, column]
    [, $line, $column] = $error['location'];
    echo "line $line, column $column: ", $error['message'], PHP_EOL;
}

// ---- css modules: the class names are scoped, the mapping gives the names to write in the html

$result = transform('.button { color: white } .button-primary { background: navy }', ['module' => true, 'beautify' => true]);

echo "\n== css modules\n", $result->code, PHP_EOL;
printf("<button class=\"%s\">Save</button>\n\n", htmlspecialchars($result->mapping['button-primary']));

// ---- the AST: read the colors of a theme, and convert them

$parsed = parse($files['theme.css']);
$arena = $parsed->arena;

echo "== theme colors\n";

foreach ($arena->walk($parsed->ast) as $node) {
    if ($arena->getType($node) !== EnumToken::DeclarationNodeType) {
        continue;
    }

    foreach ($arena->walkValues($node) as $token) {
        if ($arena->getType($token) === EnumToken::ColorTokenType) {
            // the converted color is rendered as it is: 'convertColor' => false
            $color = renderValue($arena, convertColor($arena, $token, ColorType::OKLCH), ['convertColor' => false]);
            echo $arena->getName($node), ': ', $color, PHP_EOL;
        }
    }
}

// ---- the AST: change a stylesheet, then render it

$gap = $arena->find($parsed->ast, fn (AstArena $arena, int $id): bool => $arena->getType($id) === EnumToken::DeclarationNodeType && $arena->getName($id) === '--gap');
$arena->toObject($gap)->nam = '--space';

echo "\n== renamed variable\n", render($arena, $parsed->ast)->code, PHP_EOL;
