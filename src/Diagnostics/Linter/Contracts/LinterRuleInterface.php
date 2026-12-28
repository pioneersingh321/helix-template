<?php

namespace Helix\Template\Diagnostics\Linter\Contracts;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticCategory;
use Helix\Template\Diagnostics\DiagnosticSeverity;

/**
 * LinterRuleInterface v2
 *
 * All linter rules must implement this interface.
 * Static methods expose rule metadata for IDE integration, documentation, and filtering.
 */
interface LinterRuleInterface
{
    /** Unique error code, e.g. 'BLD001' */
    public static function id(): string;

    /** Human-readable rule name, e.g. 'Path Traversal' */
    public static function name(): string;

    /** Rule category for filtering (blade:lint --category=security) */
    public static function category(): DiagnosticCategory;

    /** Default severity before any per-rule config overrides */
    public static function defaultSeverity(): DiagnosticSeverity;

    /** Whether an automated fix can be suggested for this rule */
    public static function fixable(): bool;

    /** Documentation string or URL for this rule */
    public static function documentation(): string;

    /**
     * Analyze an AST node and return Diagnostic objects (empty array if clean).
     *
     * @return Diagnostic[]
     */
    public function analyze(ASTNode $node, string $filePath): array;
}
