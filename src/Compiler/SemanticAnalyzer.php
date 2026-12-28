<?php

namespace Helix\Template\Compiler;

use Helix\Template\Compiler\AST\ASTNode;

/**
 * SemanticAnalyzer
 *
 * Coordinator running static analysis checks over the AST using independent rule visitors.
 */
class SemanticAnalyzer
{
    private string $currentPath;
    private array $rules = [];

    public function __construct(string $currentPath, DirectiveRegistry $registry)
    {
        $this->currentPath = $currentPath;
        $this->rules = [
            'duplicate_section' => new Rules\DuplicateSectionRule($currentPath),
            'unknown_directive' => new Rules\UnknownDirectiveRule($currentPath, $registry),
            'stack' => new Rules\StackRule($currentPath),
        ];
    }

    public function getRule(string $name)
    {
        return $this->rules[$name] ?? null;
    }

    /**
     * Run all rules and return collected errors and warnings.
     *
     * @return array{0: array, 1: array}
     */
    public function analyze(ASTNode $root): array
    {
        $traverser = new ASTTraverser();
        foreach ($this->rules as $rule) {
            $traverser->addVisitor($rule);
        }

        $traverser->traverse($root);

        $errors = [];
        $warnings = [];

        foreach ($this->rules as $rule) {
            $errors = array_merge($errors, $rule->getErrors());
            $warnings = array_merge($warnings, $rule->getWarnings());
        }

        return [$errors, $warnings];
    }
}
