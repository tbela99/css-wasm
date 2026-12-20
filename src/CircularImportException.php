<?php

declare(strict_types=1);

namespace TBela\CSS;

/** a file imports a file that is being imported: `a.css` imports `b.css` that imports `a.css` */
class CircularImportException extends CssException
{
    /** the start of the message of the module */
    private const MESSAGE = 'circular @import: ';

    /**
     * the files being imported, from the stylesheet to the file imported again
     *
     * @return string[]
     */
    public function getFiles(): array
    {
        return str_starts_with($this->getMessage(), self::MESSAGE) ? explode(' -> ', substr($this->getMessage(), strlen(self::MESSAGE))) : [];
    }
}
