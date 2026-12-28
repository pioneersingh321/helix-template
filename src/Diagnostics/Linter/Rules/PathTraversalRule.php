<?php

namespace Helix\Template\Diagnostics\Linter\Rules;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticCategory;
use Helix\Template\Diagnostics\DiagnosticSeverity;
use Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface;

class PathTraversalRule implements LinterRuleInterface
{
    public static function id(): string { return 'BLD001'; }
    public static function name(): string { return 'Path Traversal'; }
    public static function category(): DiagnosticCategory { return DiagnosticCategory::Security; }
    public static function defaultSeverity(): DiagnosticSeverity { return DiagnosticSeverity::Error; }
    public static function fixable(): bool { return false; }
    public static function documentation(): string
    {
        return 'Detects directory traversal sequences (../) in @include/@extends directives. '
             . 'Never allow user input to flow into view name arguments.';
    }

    public function analyze(ASTNode $node, string $filePath): array
    {
        $type = property_exists($node, 'type') ? $node->type : (property_exists($node, 'name') ? $node->name : null);
        $expr = property_exists($node, 'expression') ? $node->expression : null;

        if ($type && is_string($expr) && str_contains($expr, '..')) {
            return [new Diagnostic(
                code:       self::id(),
                rule:       self::class,
                severity:   self::defaultSeverity(),
                category:   self::category(),
                message:    "Path traversal risk in @{$type} directive: [{$expr}].",
                file:       $filePath,
                line:       $node->getLine(),
                suggestion: "Remove '..' sequences from the view argument. Use a fixed string or a config-controlled whitelist.",
                fixable:    false,
            )];
        }

        return [];
    }

    public function __invoke(ASTNode $node, string $filePath): array
    {
        return $this->analyze($node, $filePath);
    }
}
