<?php

declare(strict_types=1);

namespace TBela\CSS;

use TBela\CSS\Wasm\Runtime;

/** a source map (version 3) */
final class SourceMap implements \JsonSerializable, \Stringable
{
    /** the source map as an array */
    private array $json;

    /**
     * @param string|array|null $sourcemaps a source map: its json or its array
     */
    public function __construct(string|array|null $sourcemaps = null)
    {
        if (is_string($sourcemaps)) {
            try {
                $sourcemaps = json_decode($sourcemaps, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new CssException("invalid source map: {$e->getMessage()}");
            }
        }

        $this->json = $sourcemaps ?? ['version' => 3, 'sources' => [], 'names' => [], 'mappings' => ''];
    }

    /** kept for compatibility: the positions are computed by `find()` */
    public function computePositions(): void
    {
    }

    /** the original position of a position of the generated css */
    public function find(int $line, int $column): mixed
    {
        return Runtime::get()->call('sourceMapFind', (string) $this, $line, $column);
    }

    /** the source map as a data url */
    public function toUrl(): string
    {
        return Runtime::get()->call('sourceMapUrl', (string) $this);
    }

    /** the source map as an array */
    public function toJson(): array
    {
        return $this->json;
    }

    public function jsonSerialize(): mixed
    {
        return $this->json;
    }

    /** the source map as json */
    public function __toString(): string
    {
        return json_encode($this->json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
