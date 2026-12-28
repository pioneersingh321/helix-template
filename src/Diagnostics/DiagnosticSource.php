<?php

namespace Helix\Template\Diagnostics;

/**
 * DiagnosticSource
 *
 * Any object capable of producing Diagnostic[] for a given file and context.
 * Compiler passes, linter, security checks, and runtime validators implement this.
 */
interface DiagnosticSource
{
    /**
     * Collect diagnostics for the given file.
     *
     * @param  array<string, mixed> $context  Optional context (e.g. AST, metadata)
     * @return Diagnostic[]
     */
    public function collect(string $filePath, array $context = []): array;
}
