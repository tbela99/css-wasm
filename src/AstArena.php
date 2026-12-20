<?php

declare(strict_types=1);

namespace TBela\CSS;

use Error;
use TBela\CSS\Wasm\Api;
use TBela\CSS\Wasm\Runtime;
use TBela\CSS\Wasm\Walk;

/**
 * An arena of nodes: the AST of the parser. The columns (dataTypes, parents, ...) are read and written by the column
 * methods (getType(), setType(), ...) in the memory of the module, the column properties are copies. The other
 * methods are the methods of the arena of the module, called by name (__call()).
 */
final class AstArena
{
    /** the columns of an arena, by index */
    private const COLUMNS = [
        'dataTypes', 'parents', 'nextSibling', 'previousSibling', 'firstToken', 'lastToken', 'firstChild', 'lastChild',
        'name', 'stringValue', 'numericValue', 'unit', 'flags', 'colorType', 'spans',
    ];

    /** the methods of the arena implemented by the module */
    private const METHODS = [
        // Arena
        'allocate', 'recycle', 'internString', 'stringId', 'stringLength', 'stringCodeAt', 'stringIndexOf', 'stringEquals',
        'stringEqualsIgnoreCase', 'stringStartsWith', 'lowerStringId', 'stringFlag', 'stringText', 'releaseSourceCodes', 'getName',
        'getValue', 'getUnit', 'getStringCount', 'setFirstChild', 'setLastChild', 'setNextSibling', 'setPreviousSibling',
        'setFirstToken', 'getChildAt', 'getTokenAt', 'setChildAt', 'fieldList', 'hasField', 'field', 'fieldTokens', 'setField',
        'appendField', 'setLeft', 'getLeft', 'setRight', 'getRight', 'setOp', 'getOp', 'setOp2', 'getOp2', 'setSpan', 'copySpan',
        'getSourceId', 'getSpanStart', 'getSpanEnd', 'setSpandStart', 'setSpanEnd', 'resolveString', 'detach', 'getValueParent',
        'getValueOwner', 'find', 'findAll', 'findLast', 'findByValue', 'findValue', 'subTokens', 'findChild', 'findToken',
        'siblings', 'children', 'tokens', 'tokenCount', 'setChildren', 'setChildList', 'setTokens', 'setTokenList',
        'moveChildren', 'appendChildren', 'appendChildList', 'appendTokens', 'appendTokenList', 'appendChild', 'appendToken',
        'prependTokens', 'equalsIgnoreCase', 'startsWith', 'resize', 'compactStrings', 'mark', 'isMarked', 'release',
        'getErrors', 'setErrors', 'childCount', 'walkIds', 'internRange', 'setSourceText', 'getCapacity', 'getLastId',
        // AstArena
        'getState', 'setState', 'isInvalid', 'sourceIndex', 'setLocation', 'setTokenLocation', 'copyLocation', 'spanLocation',
        'hasLocation', 'getLocation', 'getSource', 'createStyleSheet', 'createRule', 'createAtRule', 'createDeclaration',
        'createComment', 'createToken', 'createColor', 'createFunction', 'createList', 'createBinaryExpression',
        'createFraction', 'hasFraction', 'getFraction', 'setFraction', 'numerator', 'denominator', 'str', 'setStr',
        'setUnitString', 'isNumeric', 'replaceToken', 'take', 'copyToken', 'resetToken', 'fromObject', 'toPlainObject',
        'tokenToObject', 'cloneNode', 'clone', 'indexOf', 'insertBefore', 'insertAfter', 'prependChildren', 'replaceChild',
        'hasChildren', 'getSelector', 'setSelector', 'setNameString', 'setValueString', 'expand', 'replaceCompound', 'import',
    ];

    /** the properties of the arena that are read from the module */
    private const PROPERTIES = ['root', 'current', 'transferred', 'inputLengths', 'stringEpoch', 'stringTable', 'errors'];

    /**
     * the stylesheet and the options of the last parse of the arena, null when the parser did not create it: see
     * appendText()
     *
     * @var array{int, array}|null
     */
    private ?array $appender = null;

    /**
     * @param int $size the initial capacity (nodes)
     */
    public function __construct(?int $size = 4096)
    {
        Runtime::get()->adopt($this, $size ?? 4096);
    }

    /** the names of the columns, by index (arenaColumns) */
    public static function columns(): array
    {
        return self::COLUMNS;
    }

    /** an object view of a node */
    public function toObject(int|AstArenaNode $id): AstArenaNode
    {
        return new AstArenaNode($this, $id instanceof AstArenaNode ? $id->getId() : $id);
    }

    /**
     * parse css with the options of the stylesheet of the arena, and append its nodes to the stylesheet: it acts as calling
     * parse() with the css
     *
     * @return ParseResult the stylesheet (`ast`), with the errors and the stats of the css
     */
    public function appendText(string $input): ParseResult
    {
        return Api::append($this, $this->appender, __FUNCTION__, ['input' => $input]);
    }

    /**
     * load a file, parse it with the options of the stylesheet of the arena, and append its nodes to the stylesheet
     *
     * @param string $file the path or the url of the file
     * @return ParseResult the stylesheet (`ast`), with the errors and the stats of the file
     */
    public function appendFile(string $file): ParseResult
    {
        return Api::append($this, $this->appender, __FUNCTION__, ['file' => $file, 'src' => $file]);
    }

    /**
     * renumber the nodes in document order
     *
     * @param ?array $errors the errors of a result: their nodes are updated
     * @return int[] the new id of the nodes, by old id
     */
    public function compact(?array &$errors = null): array
    {
        return self::remapErrors(Runtime::get()->call('a.compact', $this), $errors);
    }

    /**
     * renumber the nodes in document order, then release the unused memory
     *
     * @param ?array $errors the errors of a result: their nodes are updated
     * @return int[] the new id of the nodes, by old id
     */
    public function trim(?array &$errors = null): array
    {
        return self::remapErrors(Runtime::get()->call('a.trim', $this), $errors);
    }

    /** replace the node ids of the errors after the nodes are renumbered */
    private static function remapErrors(array $mapping, ?array &$errors): array
    {
        foreach ($errors ?? [] as $index => $error) {
            if (is_int($error['node'] ?? null)) {
                $errors[$index]['node'] = ($mapping[$error['node']] ?? 0) ?: null;
            }
        }

        return $mapping;
    }

    /**
     * the nodes of a tree: an iterator of node ids
     *
     * @param int|AstArenaNode $node the root of the walk
     * @param callable|array|null $filter returns a WalkerOptionEnum value, or null. Or the options: filter, reverse,
     * children, attributes
     */
    public function walk(int|AstArenaNode $node, callable|array|null $filter = null, ?bool $reverse = false): Walker
    {
        return Walk::nodes($this, self::id($node), $filter, (bool) $reverse);
    }

    /**
     * the tokens of a value, the arguments of the functions included: an iterator of token ids
     *
     * @param int|AstArenaNode|array $tokens
     * @param callable|array|null $filter returns a WalkerOptionEnum value, tokens, or null. Or the options: fn, type, event
     */
    public function walkValues(int|AstArenaNode|array $tokens, callable|array|null $filter = null, ?bool $reverse = false): Walker
    {
        return Walk::values($this, $tokens, $filter, (bool) $reverse);
    }

    // -- columns

    public function getType(int $id): int
    {
        return $this->cell(0, $id);
    }

    public function typeOf(?int $id): ?int
    {
        return $id === null ? null : $this->cell(0, $id);
    }

    public function setType(int $id, int $typ): void
    {
        $this->cell(0, $id, $typ);
    }

    public function setName(int $id, int $nameId): void
    {
        $this->cell(8, $id, $nameId);
    }

    public function setValue(int $id, int $valueId): void
    {
        $this->cell(9, $id, $valueId);
    }

    public function setNumericValue(int $id, float $value): void
    {
        $this->cell(10, $id, $value);
    }

    public function getNumericValue(int $id): int|float
    {
        $value = (float) $this->cell(10, $id);

        // an integral number is an int, like the other numbers of the module
        return floor($value) === $value && abs($value) < 9007199254740992 && !($value === 0.0 && fdiv(1, $value) < 0) ? (int) $value : $value;
    }

    public function setUnit(int $id, int $unit): void
    {
        $this->cell(11, $id, $unit);
    }

    public function setParent(int $id, int $parentId): void
    {
        $this->cell(1, $id, $parentId);
    }

    public function getParent(int $id): int
    {
        return $this->cell(1, $id);
    }

    public function getFirstChild(int $id): int
    {
        return $this->cell(6, $id);
    }

    public function getLastChild(int $id): int
    {
        return $this->cell(7, $id);
    }

    public function getNextSibling(int $id): int
    {
        return $this->cell(2, $id);
    }

    public function getPreviousSibling(int $id): int
    {
        return $this->cell(3, $id);
    }

    public function getFirstToken(int $id): int
    {
        return $this->cell(4, $id);
    }

    public function getLastToken(int $id): int
    {
        return $this->cell(5, $id);
    }

    public function setColorType(int $id, int $colorType): void
    {
        $this->cell(13, $id, $colorType);
    }

    public function getColorType(int $id): int
    {
        return $this->cell(13, $id);
    }

    public function setFlags(int $id, int $flags): void
    {
        $this->cell(12, $id, $flags);
    }

    public function getFlags(int $id): int
    {
        return $this->cell(12, $id);
    }

    public function hasFlags(int $id, int $flag): bool
    {
        return ($this->cell(12, $id) & $flag) === $flag;
    }

    /** the methods implemented by the module */
    public function __call(string $name, array $args): mixed
    {
        static $methods = null;

        // a lookup for every call: the list is indexed once
        $methods ??= array_flip(self::METHODS);

        if (!isset($methods[$name])) {
            throw new Error("Call to undefined method TBela\\CSS\\AstArena::$name()");
        }

        $args = array_values($args);

        // one or two ids: nothing is encoded
        if (is_int($args[0] ?? null) && (count($args) === 1 || (count($args) === 2 && is_int($args[1])))) {
            return Runtime::get()->direct($name, $this, ...$args);
        }

        return Runtime::get()->call("a.$name", $this, ...$args);
    }

    /**
     * the properties of the arena: root, current, transferred, stringTable, stringEpoch, errors, inputLengths and the
     * columns (copies)
     */
    public function __get(string $name): mixed
    {
        $runtime = Runtime::get();

        switch ($name) {
            case 'root':
                return 1;
            case 'current':
            case 'transferred':
            case 'inputLengths':
            case 'stringEpoch':
                return $runtime->call("a.$name", $this);
            case 'stringTable':
                return ['cache' => $runtime->call('a.stringCache', $this), 'count' => $runtime->call('a.getStringCount', $this)];
            case 'errors':
                // the errors by node id
                $errors = [];

                foreach ($runtime->call('a.errors', $this) as [$id, $list]) {
                    $errors[$id] = $list;
                }

                return $errors;
        }

        $index = array_search($name, self::COLUMNS, true);

        if ($index === false) {
            throw new Error("Undefined property: TBela\\CSS\\AstArena::\$$name");
        }

        return $runtime->column($runtime->handle($this), $index);
    }

    public function __isset(string $name): bool
    {
        return in_array($name, self::PROPERTIES, true) || in_array($name, self::COLUMNS, true);
    }

    /** the arena is released with its last object */
    public function __destruct()
    {
        Runtime::get()->release($this);
    }

    private function cell(int $column, int $id, int|float|null $value = null): int|float
    {
        $runtime = Runtime::get();

        return $runtime->cell($runtime->handle($this), $column, $id, $value);
    }

    private static function id(int|AstArenaNode $node): int
    {
        return $node instanceof AstArenaNode ? $node->getId() : $node;
    }
}
