<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Writes that go through Pest's test() and are lost.
 *
 * test() hands back a proxy to the running test case. Setting a property
 * through it reaches the test case, but appending to an array property,
 * writing an offset of one, or writing a property of a property only changes
 * a copy the proxy returned, so the test case never sees it. A test counting
 * through such a write counts nothing, and an assertion on that count passes
 * whatever ran.
 */
final class ProxyWrites
{
    /**
     * The lines of this PHP source that write through test() indirectly,
     * as "line: code".
     *
     * @return list<string>
     */
    public static function in(string $source): array
    {
        $targets = ['test\(\s*\)'];
        if (preg_match_all('/(\$\w+)\s*=\s*test\(\s*\)/', $source, $named) > 0) {
            foreach (array_unique($named[1]) as $variable) {
                $targets[] = preg_quote($variable, '/').'(?!\w)';
            }
        }
        $through = '(?:'.implode('|', $targets).')\s*->\s*\w+\s*(?:\[[^\]]*\]|->\s*\w+)';
        // An assignment of any kind (not a comparison or an arrow), an
        // increment, or unset().
        $write = '/(?:'.$through.'(?:\s*(?:\[[^\]]*\]|->\s*\w+))*\s*(?:(?:\.|\+|-|\*|\/|\?\?|%)?=(?![=>])|\+\+|--))|(?:(?:\+\+|--)\s*'.$through.')|(?:unset\s*\([^)]*'.$through.')/';
        $found = [];
        foreach (preg_split('/\R/', $source) ?: [] as $number => $line) {
            if (preg_match($write, $line) === 1) {
                $found[] = ($number + 1).': '.trim($line);
            }
        }

        return $found;
    }
}
