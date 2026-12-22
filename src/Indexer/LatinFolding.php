<?php

declare(strict_types=1);

namespace IwacSearch\Indexer;

/**
 * Lowercase Latin-1 letters and ligatures → ASCII, for lookup and sort keys
 * (never for a value a visitor reads). The one table behind the author sort
 * key, the audiovisual headings and the newspaper→country lookup. Lowercase
 * the string first: capitals are not in it.
 */
final class LatinFolding
{
    private const MAP = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
        'ç' => 'c', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
        'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
    ];

    public static function fold(string $lowercase): string
    {
        return strtr($lowercase, self::MAP);
    }
}
