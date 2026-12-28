<?php

namespace Helix\Template\Diagnostics\Linter\Rules;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\DirectiveNode;
use Helix\Template\Compiler\DirectiveRegistry;
use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticCategory;
use Helix\Template\Diagnostics\DiagnosticSeverity;
use Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface;

class UnknownDirectiveRule implements LinterRuleInterface
{
    public static function id(): string { return 'BLD010'; }
    public static function name(): string { return 'Unknown Directive'; }
    public static function category(): DiagnosticCategory { return DiagnosticCategory::Compiler; }
    public static function defaultSeverity(): DiagnosticSeverity { return DiagnosticSeverity::Warning; }
    public static function fixable(): bool { return false; }
    public static function documentation(): string
    {
        return 'Detects directives that are not registered in the Blade DirectiveRegistry. '
             . 'This may indicate a typo, a missing plugin, or an outdated directive name.';
    }

    private DirectiveRegistry $registry;

    public function __construct(?DirectiveRegistry $registry = null)
    {
        $this->registry = $registry ?? new DirectiveRegistry();
    }

    public function analyze(ASTNode $node, string $filePath): array
    {
        if ($node instanceof DirectiveNode && ! $this->registry->has($node->name)) {
            if (! str_starts_with($node->name, 'x-') && ! str_starts_with($node->name, 'slot:')) {
                return [new Diagnostic(
                    code:       self::id(),
                    rule:       self::class,
                    severity:   self::defaultSeverity(),
                    category:   self::category(),
                    message:    "Unregistered directive '@{$node->name}' detected.",
                    file:       $filePath,
                    line:       $node->getLine(),
                    suggestion: "Check for a typo in '@{$node->name}', or ensure the plugin that registers it is loaded.",
                    fixable:    false,
                )];
            }
        }
        return [];
    }

    public function __invoke(ASTNode $node, string $filePath): array
    {
        return $this->analyze($node, $filePath);
    }
}
