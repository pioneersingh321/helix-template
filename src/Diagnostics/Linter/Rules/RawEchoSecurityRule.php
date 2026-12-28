<?php

namespace Helix\Template\Diagnostics\Linter\Rules;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\EchoNode;
use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticCategory;
use Helix\Template\Diagnostics\DiagnosticSeverity;
use Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface;

class RawEchoSecurityRule implements LinterRuleInterface
{
    public static function id(): string { return 'BLD002'; }
    public static function name(): string { return 'Unsafe Raw Echo'; }
    public static function category(): DiagnosticCategory { return DiagnosticCategory::Security; }
    public static function defaultSeverity(): DiagnosticSeverity { return DiagnosticSeverity::Warning; }
    public static function fixable(): bool { return true; }
    public static function documentation(): string
    {
        return 'Detects unescaped raw echo {!! ... !!} expressions containing global superglobals '
             . '($_GET, $_POST, $_REQUEST, $_COOKIE). These are XSS vectors.';
    }

    public function analyze(ASTNode $node, string $filePath): array
    {
        if ($node instanceof EchoNode && ! $node->escaped) {
            $expr = $node->content;
            if (preg_match('/\b(_GET|_POST|_REQUEST|_COOKIE)\b/', $expr)) {
                return [new Diagnostic(
                    code:        self::id(),
                    rule:        self::class,
                    severity:    self::defaultSeverity(),
                    category:    self::category(),
                    message:     "Unescaped raw echo {!! {$expr} !!} contains un-sanitized global input.",
                    file:        $filePath,
                    line:        $node->getLine(),
                    suggestion:  "Replace {!! \$expr !!} with {{ \$expr }} to enable automatic HTML escaping.",
                    fixable:     true,
                    replacement: '{{ ' . $expr . ' }}',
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
