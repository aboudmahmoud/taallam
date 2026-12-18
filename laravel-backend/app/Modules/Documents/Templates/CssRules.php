<?php

declare(strict_types=1);

namespace App\Modules\Documents\Templates;

use App\Platform\Http\Problems\DomainProblem;

/** Template CSS may lay out and colour; it may not load, import or close the style element it sits in (Kotlin `CssRules`). */
final class CssRules
{
    private const string URL = '/url\(\s*([\'"]?)(.{0,12})/is';

    private const string BANNED = '/@import|@namespace|@charset|image-set|cross-fade|expression\s*\(|src\s*\(|[<\\\\]/i';

    public static function safe(string $css): bool
    {
        if (preg_match(self::BANNED, $css) === 1 || str_contains($css, '/*')) {
            return false;
        }
        preg_match_all(self::URL, $css, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $start = strtolower($match[2]);
            if (! str_starts_with($start, 'data:image/') && ! str_starts_with($start, 'data:font/')) {
                return false;
            }
        }

        return true;
    }

    /** The CSS without its comments, so that what is checked is exactly what is printed. */
    public static function checked(string $source): string
    {
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $source);
        if (! self::safe($css)) {
            throw new DomainProblem('unsafe-css', 'The CSS may not load anything, import, or contain < or \; images go in as data: URIs', ['field' => 'css']);
        }
        $depth = 0;
        foreach (str_split($css) as $c) {
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}' && --$depth < 0) {
                $depth = intdiv(PHP_INT_MIN, 2);
            }
        }
        if ($depth !== 0) {
            throw new DomainProblem('invalid-css', 'The braces of the CSS do not match', ['field' => 'css']);
        }

        return $css;
    }
}
