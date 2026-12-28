<?php

namespace Helix\Template\Diagnostics\Linter;

use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticSeverity;
use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface;

/**
 * ASTTraverser
 *
 * Walks the AST node hierarchy recursively, invoking registered LinterRuleInterface rules
 * and applying per-rule severity overrides. Returns a flat array of Diagnostic objects.
 */
class ASTTraverser
{
    /** @var LinterRuleInterface[] */
    private array $rules = [];

    /** @var array<class-string, DiagnosticSeverity> */
    private array $severityOverrides = [];

    public function addRule(LinterRuleInterface $rule): void
    {
        $this->rules[] = $rule;
    }

    /**
     * Set per-rule severity overrides (PHPStan-style config).
     *
     * @param array<class-string, DiagnosticSeverity> $overrides
     */
    public function setSeverityOverrides(array $overrides): void
    {
        $this->severityOverrides = $overrides;
    }

    /**
     * @return Diagnostic[]
     */
    public function traverse(ASTNode $node, string $filePath): array
    {
        $diagnostics = [];
        $this->visit($node, $filePath, $diagnostics);
        return $diagnostics;
    }

    private function visit(ASTNode $node, string $filePath, array &$diagnostics): void
    {
        foreach ($this->rules as $rule) {
            $found = $rule->analyze($node, $filePath);
            foreach ($found as $diagnostic) {
                // Apply severity override if configured
                $override = $this->severityOverrides[$rule::class] ?? null;
                if ($override !== null) {
                    $diagnostic = $diagnostic->withSeverity($override);
                }
                if (! $diagnostic->isIgnored()) {
                    $diagnostics[] = $diagnostic;
                }
            }
        }

        foreach ($node->getChildren() as $child) {
            $this->visit($child, $filePath, $diagnostics);
        }
    }
}
