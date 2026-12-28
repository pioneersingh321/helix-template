<?php

namespace Helix\Template\Diagnostics;

/**
 * SourceMap
 *
 * Resolves compiled PHP lines back to original Blade template lines
 * by reading the inline /* #line X * / metadata.
 */
class SourceMap
{
    /**
     * Resolve the original Blade line number from a compiled file and compiled line number.
     */
    public static function resolveBladeLine(string $compiledPath, int $compiledLine): ?int
    {
        if (!is_file($compiledPath)) {
            return null;
        }

        $lines = file($compiledPath);
        if ($lines === false) {
            return null;
        }

        // Search from the error line backwards for the closest /* #line X */ comment
        for ($i = min($compiledLine - 1, count($lines) - 1); $i >= 0; $i--) {
            if (preg_match('/\/\* #line (\d+) \*\//', $lines[$i], $matches)) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    /**
     * Extract a code snippet from a source file around a specific line.
     */
    public static function getSnippet(string $filePath, int $line, int $padding = 3): ?string
    {
        if (!is_file($filePath)) {
            return null;
        }

        $lines = file($filePath);
        if ($lines === false) {
            return null;
        }

        $start = max(0, $line - $padding - 1);
        $end = min(count($lines) - 1, $line + $padding - 1);

        $snippet = "";
        for ($i = $start; $i <= $end; $i++) {
            $num = $i + 1;
            $marker = ($num === $line) ? " > " : "   ";
            $snippet .= sprintf("%s%4d | %s", $marker, $num, $lines[$i]);
        }

        return $snippet;
    }
}
