<?php

namespace App\Util;

/**
 * Shared case- and accent-insensitive text matching helper.
 * Mirrors uniques-search-api (`text_search.rs`) and website `acNormalizeSearchText()`.
 */
final class TextSearch
{
    /** @var array<string, string> */
    private const DIACRITICS_FALLBACK = [
        'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a', 'Å' => 'a',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
        'Æ' => 'ae', 'æ' => 'ae', 'Œ' => 'oe', 'œ' => 'oe', 'ß' => 'ss',
        'Ç' => 'c', 'ç' => 'c', 'Ð' => 'd', 'ð' => 'd',
        'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ñ' => 'n', 'ñ' => 'n',
        'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o', 'Ø' => 'o',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
        'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ý' => 'y', 'ý' => 'y', 'ÿ' => 'y', 'Ÿ' => 'y',
        '’' => "'", '‘' => "'",
    ];

    public static function normalize(string $text): string
    {
        $s = trim($text);
        if ($s === '') {
            return '';
        }
        $s = strtr($s, ['Æ' => 'ae', 'æ' => 'ae', 'Œ' => 'oe', 'œ' => 'oe', 'ß' => 'ss', '’' => "'", '‘' => "'"]);
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $s = $decomposed;
            }
        } else {
            $s = strtr($s, self::DIACRITICS_FALLBACK);
        }
        $stripped = preg_replace('/\p{Mn}+/u', '', $s);
        if (is_string($stripped)) {
            $s = $stripped;
        }

        return mb_strtolower($s, 'UTF-8');
    }

    /**
     * Returns true when every whitespace-separated term in `$query` appears in `$haystack`
     * after case and accent folding.
     */
    public static function matches(string $haystack, string $query): bool
    {
        $q = self::normalize($query);
        if ($q === '') {
            return true;
        }
        $h = self::normalize($haystack);
        if ($h === '') {
            return false;
        }
        $terms = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($terms) || $terms === []) {
            return true;
        }
        foreach ($terms as $term) {
            if (!str_contains($h, $term)) {
                return false;
            }
        }

        return true;
    }
}
