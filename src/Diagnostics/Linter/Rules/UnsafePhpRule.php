<?php

namespace Helix\Template\Diagnostics\Linter\Rules;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\DirectiveNode;
use Helix\Template\Compiler\AST\PhpNode;
use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticCategory;
use Helix\Template\Diagnostics\DiagnosticSeverity;
use Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface;

class UnsafePhpRule implements LinterRuleInterface
{
    public static function id(): string { return 'BLD003'; }
    public static function name(): string { return 'Unsafe PHP Block'; }
    public static function category(): DiagnosticCategory { return DiagnosticCategory::Security; }
    public static function defaultSeverity(): DiagnosticSeverity { return DiagnosticSeverity::Warning; }
    public static function fixable(): bool { return false; }
    public static function documentation(): string
    {
        return 'Detects raw @php ... @endphp blocks in templates. '
             . 'PHP code in views bypasses the template sandbox and can execute arbitrary code.';
    }

    public function analyze(ASTNode $node, string $filePath): array
    {
        if ($node instanceof PhpNode || ($node instanceof DirectiveNode && $node->name === 'php')) {
            return [new Diagnostic(
                code:       self::id(),
                rule:       self::class,
                severity:   self::defaultSeverity(),
                category:   self::category(),
                message:    "Raw @php / <?php code block found in template.",
                file:       $filePath,
                line:       $node->getLine(),
                suggestion: "Move PHP logic to the controller or a view composer. Enable sandbox mode to block @php globally.",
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
