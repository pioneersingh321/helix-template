<?php

namespace Helix\Template\Diagnostics\Linter\Rules;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\ComponentNode;
use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticCategory;
use Helix\Template\Diagnostics\DiagnosticSeverity;
use Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface;
use Helix\Template\Engines\Blade\Components\ComponentRegistry;

class UnknownComponentRule implements LinterRuleInterface
{
    public static function id(): string { return 'BLD101'; }
    public static function name(): string { return 'Unknown Component'; }
    public static function category(): DiagnosticCategory { return DiagnosticCategory::Components; }
    public static function defaultSeverity(): DiagnosticSeverity { return DiagnosticSeverity::Warning; }
    public static function fixable(): bool { return false; }
    public static function documentation(): string
    {
        return "Detects <x-component> tags that cannot be resolved to a class-based Cell or an anonymous view. "
             . "This may indicate a typo, a missing component class, or a missing anonymous view file.";
    }

    private ComponentRegistry $registry;

    public function __construct(?ComponentRegistry $registry = null)
    {
        $this->registry = $registry ?? new ComponentRegistry();
    }

    public function analyze(ASTNode $node, string $filePath): array
    {
        if ($node instanceof ComponentNode) {
            $name = property_exists($node, 'name') ? $node->name : (property_exists($node, 'componentName') ? $node->componentName : null);
            if (is_string($name) && $name !== 'slot' && ! str_starts_with($name, 'slot:')) {
                $target = $this->registry->resolveCellClass($name);
                if ($target === null && $this->registry->resolveAnonymousView($name) === null) {
                    return [new Diagnostic(
                        code:       self::id(),
                        rule:       self::class,
                        severity:   self::defaultSeverity(),
                        category:   self::category(),
                        message:    "Component '<x-{$name}>' could not be resolved to a class or view.",
                        file:       $filePath,
                        line:       $node->getLine(),
                        suggestion: "Check for a typo in '<x-{$name}>'. Ensure the component class or anonymous view file exists.",
                        fixable:    false,
                    )];
                }
            }
        }
        return [];
    }

    public function __invoke(ASTNode $node, string $filePath): array
    {
        return $this->analyze($node, $filePath);
    }
}
