<?php

namespace Helix\Template\Exceptions;

use RuntimeException;
use Throwable;

/**
 * BladeCompilerException
 *
 * Detailed exception thrown during Blade compilation or evaluation errors.
 */
class BladeCompilerException extends RuntimeException
{
    private ?string $sourcePath;
    private ?int $bladeLine;
    private ?int $column;
    private ?string $snippet;
    private ?string $suggestion;

    public function __construct(
        string $message,
        ?string $sourcePath = null,
        ?int $bladeLine = null,
        ?int $column = null,
        ?string $snippet = null,
        ?string $suggestion = null,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        $this->sourcePath = $sourcePath;
        $this->bladeLine = $bladeLine;
        $this->column = $column;
        $this->suggestion = $suggestion;

        if ($snippet === null && $sourcePath !== null && is_file($sourcePath) && $bladeLine !== null) {
            $lines = @file($sourcePath);
            if ($lines !== false) {
                $start = max(0, $bladeLine - 3);
                $end = min(count($lines), $bladeLine + 2);
                $snippetLines = [];
                for ($i = $start; $i < $end; $i++) {
                    $num = $i + 1;
                    $prefix = ($num === $bladeLine) ? ' > ' : '   ';
                    $snippetLines[] = sprintf('%s%3d | %s', $prefix, $num, rtrim($lines[$i]));
                }
                $snippet = implode("\n", $snippetLines);
            }
        }
        $this->snippet = $snippet;

        $fullMessage = $message;
        if ($sourcePath !== null) {
            $fullMessage .= " in " . $sourcePath;
            if ($bladeLine !== null) {
                $fullMessage .= " on line " . $bladeLine;
                if ($column !== null) {
                    $fullMessage .= ", column " . $column;
                }
            }
        }
        if ($snippet !== null) {
            $fullMessage .= "\nContext:\n" . $snippet;
        }
        if ($suggestion !== null) {
            $fullMessage .= "\nSuggestion: " . $suggestion;
        }

        parent::__construct($fullMessage, $code, $previous);
    }

    public function getSourcePath(): ?string
    {
        return $this->sourcePath;
    }

    public function getBladeLine(): ?int
    {
        return $this->bladeLine;
    }

    public function getColumn(): ?int
    {
        return $this->column;
    }

    public function getSnippet(): ?string
    {
        return $this->snippet;
    }

    public function getSuggestion(): ?string
    {
        return $this->suggestion;
    }
}
