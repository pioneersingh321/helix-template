<?php

namespace Helix\Template\Compiler;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\HtmlNode;
use Helix\Template\Compiler\AST\DirectiveNode;

/**
 * Optimizer
 *
 * Optimizes the Abstract Syntax Tree (AST) by performing passes:
 * - HTML Consolidation (merging adjacent HtmlNode elements)
 * - Dead Code Pruning (removing statically unreachable nodes)
 */
class Optimizer
{
    private array $passes = [];

    public function __construct()
    {
        $this->registerPass(new Passes\ConstantFoldingPass(), 10);
        $this->registerPass(new Passes\DeadCodePruningPass(), 20);
        $this->registerPass(new Passes\HtmlMergePass(), 30);
    }

    public function registerPass(Passes\OptimizationPassInterface $pass, int $priority = 100): void
    {
        $this->passes[] = [
            'pass' => $pass,
            'priority' => $priority,
            'class' => get_class($pass),
        ];
        $this->sortPasses();
    }

    public function removePass(string $passClass): void
    {
        foreach ($this->passes as $i => $entry) {
            if ($entry['class'] === $passClass || is_subclass_of($entry['class'], $passClass)) {
                unset($this->passes[$i]);
            }
        }
        $this->passes = array_values($this->passes);
    }

    public function getPasses(): array
    {
        return array_map(fn($e) => $e['pass'], $this->passes);
    }

    private function sortPasses(): void
    {
        usort($this->passes, fn($a, $b) => $a['priority'] <=> $b['priority']);
    }

    /**
     * Optimize the AST.
     */
    public function optimize(ASTNode $node): ASTNode
    {
        foreach ($this->passes as $entry) {
            $node = $entry['pass']->optimize($node);
        }
        return $node;
    }
}
