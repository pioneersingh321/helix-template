<?php

namespace Helix\Template\Diagnostics\Linter;

use Helix\Template\Compiler\DirectiveRegistry;
use Helix\Template\Compiler\Lexer;
use Helix\Template\Compiler\Parser;
use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticCategory;
use Helix\Template\Diagnostics\DiagnosticSeverity;
use Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface;

/**
 * BladeLinter
 *
 * Static analysis engine for Blade template security & quality rules.
 * Supports category filtering, per-rule severity overrides (PHPStan-style),
 * and plugin-contributed rule registration.
 */
class BladeLinter
{
    private ASTTraverser $traverser;

    /** @var LinterRuleInterface[] */
    private array $rules = [];

    /**
     * @param array<class-string, DiagnosticSeverity|string> $ruleConfig  PHPStan-style per-rule severity overrides
     * @param string|null $categoryFilter  Optional category filter (DiagnosticCategory value)
     */
    public function __construct(
        private array   $ruleConfig     = [],
        private ?string $categoryFilter = null,
    ) {
        $this->traverser = new ASTTraverser();

        // Register built-in rules
        $this->registerRule(new Rules\PathTraversalRule());
        $this->registerRule(new Rules\RawEchoSecurityRule());
        $this->registerRule(new Rules\UnsafePhpRule());
        $this->registerRule(new Rules\UnknownDirectiveRule());
        $this->registerRule(new Rules\UnknownComponentRule());

        $this->applyConfig();
    }

    public function registerRule(LinterRuleInterface $rule): void
    {
        $this->rules[]   = $rule;
        $this->traverser->addRule($rule);
    }

    private function applyConfig(): void
    {
        $overrides = [];
        foreach ($this->ruleConfig as $ruleClass => $severity) {
            if (is_string($severity)) {
                $severity = DiagnosticSeverity::from($severity);
            }
            $overrides[$ruleClass] = $severity;
        }
        $this->traverser->setSeverityOverrides($overrides);
    }

    /** @return Diagnostic[] */
    public function lintFile(string $filePath): array
    {
        if (! is_file($filePath)) {
            return [];
        }
        return $this->lintString(file_get_contents($filePath), $filePath);
    }

    /** @return Diagnostic[] */
    public function lintString(string $source, string $filePath = 'inline.blade.php'): array
    {
        $lexer  = new Lexer();
        $tokens = $lexer->tokenize($source);

        $parser = new Parser(new DirectiveRegistry(), $filePath);
        $ast    = $parser->parse($tokens);

        $diagnostics = $this->traverser->traverse($ast, $filePath);

        if ($this->categoryFilter !== null) {
            $filter      = $this->categoryFilter;
            $diagnostics = array_values(array_filter(
                $diagnostics,
                fn(Diagnostic $d) => $d->category->value === $filter,
            ));
        }

        return $diagnostics;
    }

    /** @return Diagnostic[] */
    public function lintDirectory(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $diagnostics = [];
        $iterator    = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                try {
                    array_push($diagnostics, ...$this->lintFile($file->getRealPath()));
                } catch (\Throwable $e) {
                    $diagnostics[] = new Diagnostic(
                        code:     'BLD000',
                        rule:     'ParserError',
                        severity: DiagnosticSeverity::Error,
                        category: DiagnosticCategory::Compiler,
                        message:  $e->getMessage(),
                        file:     $file->getRealPath(),
                        line:     1,
                    );
                }
            }
        }

        return $diagnostics;
    }
}
