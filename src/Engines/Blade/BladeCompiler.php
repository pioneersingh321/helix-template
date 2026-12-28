<?php

namespace Helix\Template\Engines\Blade;

use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Runtime\BladeContext;

/**
 * BladeCompiler
 *
 * Pure string-in / PHP-string-out compiler. No I/O.
 *
 * Compilation passes (order is mandatory — see AGENT.md):
 *
 *   stashVerbatim  → comments → escapedEchoes → phpBlocks
 *   → auth → layout → sections → stacks → includes
 *   → control → loops → switches → once
 *   → extras (set/unset/dump/dd/env/error/can/hasSection/inject/attributes/class/style)
 *   → utilities (csrf/method/json)
 *   → customDirectives
 *   → echoes
 *   → restore verbatim
 */
use Helix\Template\Enums\CompilerPassPriority;
use Helix\Template\Compiler\DirectiveRegistry;
use Helix\Template\Compiler\Cache\ASTCache;

class BladeCompiler
{
    private ?string $currentPath = null;

    /** @var array<string, array{name: string, callback: callable, priority: int}> */
    private array $passes = [];

    /** @var array<string, string>  STX+N+ETX → verbatim content */
    private array $verbatimBlocks = [];

    /** Counter for unique loop-data variable names ($__loop_0, $__loop_1 …) */
    private int $loopCounter = 0;

    private DirectiveRegistry $directiveRegistry;
    private ?ASTCache $astCache = null;

    public function __construct()
    {
        $this->directiveRegistry = new DirectiveRegistry();
        $this->registerDefaultPasses();
    }

    public function setASTCache(?ASTCache $astCache): self
    {
        $this->astCache = $astCache;
        return $this;
    }

    public function getASTCache(): ?Compiler\Cache\ASTCache
    {
        return $this->astCache;
    }

    private function registerDefaultPasses(): void
    {
        $this->addPass('stashVerbatim', fn ($s) => $this->stashVerbatim($s), CompilerPassPriority::STASH_VERBATIM);
        $this->addPass('compileComments', fn ($s) => $this->compileComments($s), CompilerPassPriority::COMMENTS);
        $this->addPass('compileEscapedEchoes', fn ($s) => $this->compileEscapedEchoes($s), CompilerPassPriority::ESCAPED_ECHOES);
        $this->addPass('compilePhpBlocks', fn ($s) => $this->compilePhpBlocks($s), CompilerPassPriority::PHP_BLOCKS);
        $this->addPass('compileAuth', fn ($s) => $this->compileAuth($s), CompilerPassPriority::AUTH);
        $this->addPass('compileLayout', fn ($s) => $this->compileLayout($s), CompilerPassPriority::LAYOUT);
        $this->addPass('compileSections', fn ($s) => $this->compileSections($s), CompilerPassPriority::SECTIONS);
        $this->addPass('compileStacks', fn ($s) => $this->compileStacks($s), CompilerPassPriority::STACKS);
        $this->addPass('compileIncludes', fn ($s) => $this->compileIncludes($s), CompilerPassPriority::INCLUDES);
        $this->addPass('compileControl', fn ($s) => $this->compileControl($s), CompilerPassPriority::CONTROL);
        $this->addPass('compileLoops', fn ($s) => $this->compileLoops($s), CompilerPassPriority::LOOPS);
        $this->addPass('compileSwitches', fn ($s) => $this->compileSwitches($s), CompilerPassPriority::SWITCHES);
        $this->addPass('compileOnce', fn ($s) => $this->compileOnce($s), CompilerPassPriority::ONCE);
        $this->addPass('compileExtras', fn ($s) => $this->compileExtras($s), CompilerPassPriority::EXTRAS);
        $this->addPass('compileUtilities', fn ($s) => $this->compileUtilities($s), CompilerPassPriority::UTILITIES);
        $this->addPass('compileCustomDirectives', fn ($s) => $this->compileCustomDirectives($s), CompilerPassPriority::CUSTOM_DIRECTIVES);
        $this->addPass('compileEchoes', fn ($s) => $this->compileEchoes($s), CompilerPassPriority::ECHOES);
    }

    // ═════════════════════════════════════════════════════════════════════
    // Public API
    // ═════════════════════════════════════════════════════════════════════

    public function addPass(string $name, callable $callback, CompilerPassPriority|int $priority = 100): self
    {
        $priorityValue = $priority instanceof CompilerPassPriority ? $priority->value : $priority;
        $this->passes[$name] = [
            'name'     => $name,
            'callback' => $callback,
            'priority' => $priorityValue,
        ];
        return $this;
    }

    public function before(string $target, callable $callback): self
    {
        if (isset($this->passes[$target])) {
            $priority = $this->passes[$target]['priority'] - 1;
            while ($this->hasPriority($priority)) {
                $priority--;
            }
            $uniqName = $target . '_before_' . uniqid();
            $this->addPass($uniqName, $callback, $priority);
        }
        return $this;
    }

    public function after(string $target, callable $callback): self
    {
        if (isset($this->passes[$target])) {
            $priority = $this->passes[$target]['priority'] + 1;
            while ($this->hasPriority($priority)) {
                $priority++;
            }
            $uniqName = $target . '_after_' . uniqid();
            $this->addPass($uniqName, $callback, $priority);
        }
        return $this;
    }

    public function addCompilerPass(\Helix\Template\Contracts\CompilerPass $pass, CompilerPassPriority|int $priority = 100): self
    {
        $name = get_class($pass) . '_' . uniqid();
        $this->addPass($name, fn ($s, $ctx) => $pass->compile($s, $ctx), $priority);
        return $this;
    }

    private function hasPriority(int $priority): bool
    {
        foreach ($this->passes as $pass) {
            if ($pass['priority'] === $priority) {
                return true;
            }
        }
        return false;
    }

    public function getCurrentPath(): ?string
    {
        return $this->currentPath;
    }

    public array $lastWarnings = [];

    public function getLastWarnings(): array
    {
        return $this->lastWarnings;
    }

    public function compile(string $source, CompilerContext|string $context = ''): string
    {
        if ($context instanceof CompilerContext) {
            $this->currentPath = $context->getPath();
        } else {
            $this->currentPath = (string)$context;
        }

        if (is_string($context)) {
            $context = new CompilerContext($context, \Config\Services::templateEngine());
        }

        if ($context instanceof CompilerContext) {
            \Helix\Template\Engines\Blade\Components\ComponentRegistry::setViewsPath($context->getEngine()->getViewsPath());
        }

        $this->verbatimBlocks = [];
        $this->loopCounter    = 0;

        uasort($this->passes, fn ($a, $b) => $a['priority'] <=> $b['priority']);

        // Run non-default (external/custom) compiler passes first (like ComponentPass)
        $defaultPassNames = [
            'stashVerbatim', 'compileComments', 'compileEscapedEchoes', 'compilePhpBlocks', 'compileAuth',
            'compileLayout', 'compileSections', 'compileStacks', 'compileIncludes', 'compileControl',
            'compileLoops', 'compileSwitches', 'compileOnce', 'compileExtras', 'compileUtilities',
            'compileCustomDirectives', 'compileEchoes'
        ];

        $s = $source;
        foreach ($this->passes as $pass) {
            if (!in_array($pass['name'], $defaultPassNames, true)) {
                $s = ($pass['callback'])($s, $context);
            }
        }

        $profiler = $context->getEngine()?->getProfiler();

        // 1 & 2. AST Cache check or Lex + Parse
        $ast = null;
        $mtime = ($this->currentPath !== null && is_file($this->currentPath)) ? filemtime($this->currentPath) : 0;
        if ($this->astCache !== null && $this->currentPath !== null && $mtime > 0) {
            $ast = $this->astCache->get($this->currentPath, $mtime);
        }

        if ($ast === null) {
            // 1. Lex Source
            $tLex = microtime(true);
            $lexer = new \Helix\Template\Compiler\Lexer();
            $tokens = $lexer->tokenize($s);
            if ($profiler !== null) {
                $profiler->recordPassTiming('lexer', round((microtime(true) - $tLex) * 1000, 3));
            }

            // 2. Parse (checks balancing, unknown directives, duplicate sections)
            $tParse = microtime(true);
            $parser = new \Helix\Template\Compiler\Parser($this->directiveRegistry, $this->currentPath ?? '');
            $ast = $parser->parse($tokens);
            if ($profiler !== null) {
                $profiler->recordPassTiming('parser', round((microtime(true) - $tParse) * 1000, 3));
            }

            // Throw any critical parser recovery errors collected
            if (!empty($parser->errors)) {
                throw $parser->errors[0];
            }

            if ($this->astCache !== null && $this->currentPath !== null) {
                $this->astCache->put($this->currentPath, $ast);
            }
        }

        $engineConfig = $context->getEngine()?->getConfig();
        if (($engineConfig?->sandboxMode ?? false) || (($engineConfig?->security['sandbox'] ?? false) === true)) {
            \Helix\Template\Security\CompilerSandbox::validateAST($ast);
        }

        // 3. Semantic Analysis Visitor (Coordinator runs independent rules)
        $tSem = microtime(true);
        $analyzer = new \Helix\Template\Compiler\SemanticAnalyzer($this->currentPath ?? '', $this->directiveRegistry);
        list($errors, $warnings) = $analyzer->analyze($ast);
        if ($profiler !== null) {
            $profiler->recordPassTiming('semantic', round((microtime(true) - $tSem) * 1000, 3));
        }

        if (!empty($errors)) {
            throw $errors[0];
        }

        // 4. Unused stack detection (resolve from analyzer rule output)
        $stackRule = $analyzer->getRule('stack');
        $unusedStackWarnings = $this->checkUnusedStacks($stackRule ? $stackRule->getPushedStacks() : [], $this->currentPath ?? '');
        $parserWarnings = isset($parser) ? $parser->warnings : [];
        foreach ($unusedStackWarnings as $warn) {
            $parserWarnings[] = $warn;
        }

        $this->lastWarnings = array_merge($parserWarnings, $warnings);

        // 5. Optimize AST
        $tOpt = microtime(true);
        $optimizer = new \Helix\Template\Compiler\Optimizer();
        $optimizedAst = $optimizer->optimize($ast);
        if ($profiler !== null) {
            $profiler->recordPassTiming('optimizer', round((microtime(true) - $tOpt) * 1000, 3));
        }

        // 6. Generate Code
        $tGen = microtime(true);
        $codeGen = new \Helix\Template\Compiler\CodeGeneratorVisitor($this->directiveRegistry->getCustomDirectives(), $this->currentPath ?? '');
        $compiledCode = $codeGen->generate($optimizedAst);
        if ($profiler !== null) {
            $profiler->recordPassTiming('generator', round((microtime(true) - $tGen) * 1000, 3));
        }

        return $compiledCode;
    }

    private function checkUnusedStacks(array $pushed, string $currentPath): array
    {
        if (empty($currentPath) || !is_file($currentPath) || empty($pushed)) {
            return [];
        }

        $warnings = [];
        $declared = [];

        // Look up transitive dependencies to see if they declare the stack
        try {
            $blade = \Config\Services::templateEngine();
            $visited = [];
            $allDeps = $blade->getCache()->getTransitiveDependencies($currentPath, $visited);
            foreach ($allDeps as $depPath) {
                if (is_file($depPath)) {
                    $depContent = file_get_contents($depPath);
                    preg_match_all('/@stack\s*\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $depContent, $m);
                    foreach ($m[1] as $sName) {
                        $declared[] = $sName;
                    }
                }
            }
        } catch (\Throwable) {
            // Ignore errors during dependency lookup
        }

        // Flag pushed stacks that are not declared anywhere
        foreach ($pushed as $p) {
            $stackName = $p['name'];
            if (!in_array($stackName, $declared, true)) {
                $warnings[] = [
                    'message' => "Unused stack '{$stackName}' pushed to (no @stack('{$stackName}') declared in rendering tree)",
                    'line' => $p['line'],
                    'column' => $p['column']
                ];
            }
        }

        return $warnings;
    }

    public function validateDirectives(string $source): void
    {
        $pattern = '/@(if|unless|isset|auth|guest|can|cannot|production|env|error|once|verbatim|section|push|prepend|pushonce|foreach|forelse|for|while|switch|endif|endunless|endisset|endauth|endguest|endcan|endcannot|endproduction|endenv|enderror|endonce|endverbatim|endsection|stop|overwrite|show|endpush|endprepend|endpushonce|endforeach|endforelse|endfor|endwhile|endswitch)\b/s';

        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

        $stack = [];
        $openTags = [
            'if' => 'endif',
            'unless' => 'endunless',
            'isset' => 'endisset',
            'auth' => 'endauth',
            'guest' => 'endguest',
            'can' => 'endcan',
            'cannot' => 'endcannot',
            'production' => 'endproduction',
            'env' => 'endenv',
            'error' => 'enderror',
            'once' => 'endonce',
            'verbatim' => 'endverbatim',
            'section' => ['endsection', 'stop', 'overwrite', 'show'],
            'push' => 'endpush',
            'prepend' => 'endprepend',
            'pushonce' => 'endpushonce',
            'foreach' => 'endforeach',
            'forelse' => 'endforelse',
            'for' => 'endfor',
            'while' => 'endwhile',
            'switch' => 'endswitch',
        ];

        $closeTags = [];
        foreach ($openTags as $open => $close) {
            if (is_array($close)) {
                foreach ($close as $c) {
                    $closeTags[$c] = $open;
                }
            } else {
                $closeTags[$close] = $open;
            }
        }

        foreach ($matches[1] as $match) {
            $tag = $match[0];
            $offset = $match[1];
            $line = substr_count($source, "\n", 0, $offset) + 1;

            if (isset($openTags[$tag])) {
                $stack[] = ['tag' => $tag, 'line' => $line];
            } elseif (isset($closeTags[$tag])) {
                if (empty($stack)) {
                    throw new \Helix\Template\Exceptions\BladeCompilerException(
                        "Unmatched closing directive '@{$tag}'",
                        $this->currentPath,
                        $line,
                        \Helix\Template\Diagnostics\SourceMap::getSnippet($this->currentPath ?? '', $line)
                    );
                }

                $last = array_pop($stack);
                $expectedOpen = $closeTags[$tag];
                if ($last['tag'] !== $expectedOpen) {
                    throw new \Helix\Template\Exceptions\BladeCompilerException(
                        "Mismatched closing directive '@{$tag}', expected closing for '@{$last['tag']}' (opened on line {$last['line']})",
                        $this->currentPath,
                        $line,
                        \Helix\Template\Diagnostics\SourceMap::getSnippet($this->currentPath ?? '', $line)
                    );
                }
            }
        }

        if (!empty($stack)) {
            $unclosed = array_pop($stack);
            throw new \Helix\Template\Exceptions\BladeCompilerException(
                "Unclosed directive '@{$unclosed['tag']}'",
                $this->currentPath,
                $unclosed['line'],
                \Helix\Template\Diagnostics\SourceMap::getSnippet($this->currentPath ?? '', $unclosed['line'])
            );
        }
    }

    /**
     * Register a custom compile-time directive.
     * Called by BladeEngine::directive().
     *
     * @param callable(string): string $handler  Receives the expression (no outer parens),
     *                                           must return a PHP code string.
     */
    public function addDirective(string $name, callable $handler): void
    {
        $this->directiveRegistry->register($name, $handler);
    }

    public function getDirectiveRegistry(): Compiler\DirectiveRegistry
    {
        return $this->directiveRegistry;
    }

    // ═════════════════════════════════════════════════════════════════════
    // Passes 1–13  (unchanged from v1, plus forelse/loop fixes)
    // ═════════════════════════════════════════════════════════════════════

    private function stashVerbatim(string $s): string
    {
        return preg_replace_callback(
            '/@verbatim(.*?)@endverbatim/s',
            function (array $m): string {
                $newlines = substr_count($m[0], "\n");
                $token = "\x02" . count($this->verbatimBlocks) . "\x03" . str_repeat("\n", $newlines);
                $this->verbatimBlocks[$token] = $m[1];
                return $token;
            },
            $s
        );
    }

    private function compileComments(string $s): string
    {
        return preg_replace_callback('/\{\{--.*?--\}\}/s', function ($m) {
            return str_repeat("\n", substr_count($m[0], "\n"));
        }, $s);
    }

    private function compileEscapedEchoes(string $s): string
    {
        $s = preg_replace_callback(
            '/@\{\{(.*?)\}\}/s',
            function (array $m): string {
                $newlines = substr_count($m[0], "\n");
                $token = "\x02" . count($this->verbatimBlocks) . "\x03" . str_repeat("\n", $newlines);
                $this->verbatimBlocks[$token] = '{{' . $m[1] . '}}';
                return $token;
            },
            $s
        );

        $s = preg_replace_callback(
            '/@\{!!(.*?)!!\}/s',
            function (array $m): string {
                $newlines = substr_count($m[0], "\n");
                $token = "\x02" . count($this->verbatimBlocks) . "\x03" . str_repeat("\n", $newlines);
                $this->verbatimBlocks[$token] = '{!!' . $m[1] . '!!}';
                return $token;
            },
            $s
        );

        return $s;
    }

    private function compilePhpBlocks(string $s): string
    {
        return preg_replace('/@php(.*?)@endphp/s', '<?php$1?>', $s);
    }

    private function compileAuth(string $s): string
    {
        // Parametrised forms first (before bare @auth/@guest)
        $s = $this->matchParenthesised('@auth', $s, fn ($expr) => "<?php if(auth()->hasRole({$expr})): ?>");
        $s = $this->matchParenthesised('@guest', $s, fn ($expr) => "<?php if(!auth()->hasRole({$expr})): ?>");
        $s = preg_replace('/@auth\b/',  '<?php if(auth()->isLoggedIn()): ?>',  $s);
        $s = preg_replace('/@guest\b/', '<?php if(!auth()->isLoggedIn()): ?>', $s);
        $s = preg_replace('/@endauth\b/',  '<?php endif; ?>', $s);
        $s = preg_replace('/@endguest\b/', '<?php endif; ?>', $s);
        return $s;
    }

    private function compileLayout(string $s): string
    {
        $s = preg_replace(
            '/@extends\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            '<?php $__blade->extend($1); ?>',
            $s
        );

        $s = $this->matchParenthesised('@yield', $s, function (string $expr): string {
            if (preg_match('/^\s*(\'[^\']*\'|"[^"]*")\s*(?:,\s*(.+))?$/s', $expr, $m)) {
                $name = $m[1];
                $default = (isset($m[2]) && $m[2] !== '') ? trim($m[2]) : "''";
                return "<?php echo \$__blade->yieldSection({$name}, {$default}); ?>";
            }
            return "<?php echo \$__blade->yieldSection({$expr}); ?>";
        });

        return $s;
    }

    private function compileSections(string $s): string
    {
        $s = $this->matchParenthesised('@section', $s, function (string $expr): string {
            if (preg_match('/^\s*(\'[^\']*\'|"[^"]*")\s*,\s*(.+)$/s', $expr, $m)) {
                return "<?php \$__blade->startSection({$m[1]}); ob_start(); echo {$m[2]}; \$__blade->stopSection(ob_get_clean()); ?>";
            }
            return "<?php \$__blade->startSection({$expr}); ob_start(); ?>";
        });

        $s = preg_replace('/@endsection\b/', '<?php $__blade->stopSection(ob_get_clean()); ?>', $s);
        $s = preg_replace('/@stop\b/',       '<?php $__blade->stopSection(ob_get_clean()); ?>', $s);
        $s = preg_replace('/@overwrite\b/',  '<?php $__blade->stopSection(ob_get_clean(), true); ?>', $s);
        $s = preg_replace('/@show\b/',       '<?php echo $__blade->showSection(); ?>', $s);

        return $s;
    }

    private function compileStacks(string $s): string
    {
        // ── @pushonce('stack', 'key') ─────────────────────────────────────
        $s = preg_replace(
            '/@pushonce\s*\(\s*(\'[^\']*\'|"[^"]*")\s*,\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            '<?php if($__blade->once($2)): $__stackNames[] = $1; ob_start(); ?>',
            $s
        );
        $s = preg_replace('/@endpushonce\b/', '<?php $__blade->push(array_pop($__stackNames), ob_get_clean()); endif; ?>', $s);

        // Stack name stored into runtime $__stackNames[] so @endpush can pop it
        $s = preg_replace(
            '/@push\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            '<?php $__stackNames[] = $1; ob_start(); ?>',
            $s
        );
        $s = preg_replace(
            '/@prepend\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            '<?php $__stackNames[] = $1; ob_start(); ?>',
            $s
        );
        $s = preg_replace('/@endpush\b/',    '<?php $__blade->push(array_pop($__stackNames), ob_get_clean()); ?>', $s);
        $s = preg_replace('/@endprepend\b/', '<?php $__blade->push(array_pop($__stackNames), ob_get_clean(), true); ?>', $s);
        $s = preg_replace(
            '/@stack\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            '<?php echo $__blade->renderStack($1); ?>',
            $s
        );
        return $s;
    }

    private function compileIncludes(string $s): string
    {
        $s = $this->matchParenthesised('@includeIf', $s, function (string $expr): string {
            return "<?php echo \$__blade->includeViewIf(\$__data, {$expr}); ?>";
        });

        $s = $this->matchParenthesised('@includeWhen', $s, function (string $expr): string {
            if (preg_match('/^(.+?)\s*,\s*(.+)$/s', $expr, $m)) {
                $cond = trim($m[1]);
                $rest = trim($m[2]);
                return "<?php if({$cond}): echo \$__blade->includeViewIf(\$__data, {$rest}); endif; ?>";
            }
            return "<?php if({$expr}): echo \$__blade->includeViewIf(\$__data, 'unknown_view'); endif; ?>";
        });

        $s = $this->matchParenthesised('@includeUnless', $s, function (string $expr): string {
            if (preg_match('/^(.+?)\s*,\s*(.+)$/s', $expr, $m)) {
                $cond = trim($m[1]);
                $rest = trim($m[2]);
                return "<?php if(!({$cond})): echo \$__blade->includeViewIf(\$__data, {$rest}); endif; ?>";
            }
            return "<?php if(!({$expr})): echo \$__blade->includeViewIf(\$__data, 'unknown_view'); endif; ?>";
        });

        $s = $this->matchParenthesised('@includeFirst', $s, function (string $expr): string {
            return "<?php echo \$__blade->includeFirst(\$__data, {$expr}); ?>";
        });

        $s = $this->matchParenthesised('@include', $s, function (string $expr): string {
            return "<?php echo \$__blade->includeView(\$__data, {$expr}); ?>";
        });

        return $s;
    }

    private function compileControl(string $s): string
    {
        $s = $this->matchParenthesised('@if', $s, fn ($expr) => "<?php if({$expr}): ?>");
        $s = $this->matchParenthesised('@elseif', $s, fn ($expr) => "<?php elseif({$expr}): ?>");
        $s = preg_replace('/@else\b/',                '<?php else: ?>',            $s);
        $s = preg_replace('/@endif\b/',               '<?php endif; ?>',           $s);
        $s = $this->matchParenthesised('@unless', $s, fn ($expr) => "<?php if(!({$expr})): ?>");
        $s = preg_replace('/@endunless\b/',           '<?php endif; ?>',           $s);
        $s = $this->matchParenthesised('@isset', $s, fn ($expr) => "<?php if(isset({$expr})): ?>");
        $s = preg_replace('/@endisset\b/',            '<?php endif; ?>',           $s);
        return $s;
    }

    private function compileLoops(string $s): string
    {
        // @foreach — iterable stored in $__loop_N to avoid double-evaluation
        $s = $this->matchParenthesised('@foreach', $s, function (string $expr): string {
            if (preg_match('/^(.+?)\s+as\s+(.+?)$/is', $expr, $m)) {
                $n = $this->loopCounter++;
                $items = trim($m[1]);
                $var = trim($m[2]);
                return "<?php \$__loop_{$n} = {$items}; \$__blade->pushLoop(\$__loop_{$n}); "
                    . "foreach(\$__loop_{$n} as {$var}): \$loop = \$__blade->tickLoop(); ?>";
            }
            return "<?php foreach({$expr}): ?>";
        });
        $s = preg_replace('/@endforeach\b/', '<?php endforeach; $loop = $__blade->popLoop(); ?>', $s);

        // @forelse … @empty … @endforelse
        $s = $this->matchParenthesised('@forelse', $s, function (string $expr): string {
            if (preg_match('/^(.+?)\s+as\s+(.+?)$/is', $expr, $m)) {
                $n = $this->loopCounter++;
                $items = trim($m[1]);
                $var = trim($m[2]);
                return "<?php \$__loop_{$n} = {$items}; \$__blade->pushLoop(\$__loop_{$n}); "
                    . "if(!empty(\$__loop_{$n})): foreach(\$__loop_{$n} as {$var}): \$loop = \$__blade->tickLoop(); ?>";
            }
            return "<?php if({$expr}): ?>";
        });
        // @empty is reserved for forelse (see Known Limitations in AGENT.md)
        $s = preg_replace('/@empty\b/',     '<?php endforeach; $loop = $__blade->popLoop(); else: ?>', $s);
        $s = preg_replace('/@endforelse\b/', '<?php endif; ?>', $s);

        $s = $this->matchParenthesised('@for', $s, fn ($expr) => "<?php for({$expr}): ?>");
        $s = preg_replace('/@endfor\b/',            '<?php endfor; ?>',    $s);
        $s = $this->matchParenthesised('@while', $s, fn ($expr) => "<?php while({$expr}): ?>");
        $s = preg_replace('/@endwhile\b/',          '<?php endwhile; ?>',  $s);

        // Conditional break/continue before bare forms
        $s = $this->matchParenthesised('@break', $s, fn ($expr) => "<?php if({$expr}) break; ?>");
        $s = $this->matchParenthesised('@continue', $s, fn ($expr) => "<?php if({$expr}) continue; ?>");
        $s = preg_replace('/@break\b/',              '<?php break; ?>',            $s);
        $s = preg_replace('/@continue\b/',           '<?php continue; ?>',         $s);

        return $s;
    }

    private function compileSwitches(string $s): string
    {
        $s = $this->matchParenthesised('@switch', $s, fn ($expr) => "<?php switch({$expr}): ?>");
        $s = $this->matchParenthesised('@case', $s, fn ($expr) => "<?php case {$expr}: ?>");
        $s = preg_replace('/@default\b/',            '<?php default: ?>',     $s);
        $s = preg_replace('/@endswitch\b/',          '<?php endswitch; ?>',  $s);
        return $s;
    }

    private function compileOnce(string $s): string
    {
        return preg_replace_callback(
            '/@once(.*?)@endonce/s',
            function (array $m): string {
                $key = md5($m[1]);
                return "<?php if(\$__blade->once('{$key}')): ?>{$m[1]}<?php endif; ?>";
            },
            $s
        );
    }

    // ═════════════════════════════════════════════════════════════════════
    // Pass 14 — Extras (BladeOne-inspired + Blade 9+ directives)
    // ═════════════════════════════════════════════════════════════════════

    private function compileExtras(string $s): string
    {
        // ── @set($var = expression) ───────────────────────────────────────
        $s = $this->matchParenthesised('@set', $s, fn ($expr) => "<?php {$expr}; ?>");

        // ── @unset($var) ──────────────────────────────────────────────────
        $s = $this->matchParenthesised('@unset', $s, fn ($expr) => "<?php unset({$expr}); ?>");

        // ── @dump($var) / @dd($var) ───────────────────────────────────────
        $s = $this->matchParenthesised('@dump', $s, fn ($expr) => "<?php var_dump({$expr}); ?>");
        $s = $this->matchParenthesised('@dd', $s, fn ($expr) => "<?php var_dump({$expr}); exit(1); ?>");

        // ── @env('local') / @endenv ───────────────────────────────────────
        $s = $this->matchParenthesised('@env', $s, fn ($expr) => "<?php if(in_array(ENVIRONMENT, [{$expr}], true)): ?>");
        $s = preg_replace('/@endenv\b/', '<?php endif; ?>', $s);

        // ── @production / @endproduction ──────────────────────────────────
        $s = preg_replace('/@production\b/',    "<?php if(ENVIRONMENT === 'production'): ?>", $s);
        $s = preg_replace('/@endproduction\b/', '<?php endif; ?>',                            $s);

        // ── @error('field') / @enderror ───────────────────────────────────
        // Sets $message inside the block (mirrors Laravel Blade @error).
        // Requires BladeEngine::setErrorHandler() to be configured.
        $s = preg_replace_callback(
            '/@error\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            fn (array $m): string =>
                "<?php if(\$__blade->hasError({$m[1]})): \$message = \$__blade->getError({$m[1]}); ?>",
            $s
        );
        $s = preg_replace('/@enderror\b/', '<?php unset($message); endif; ?>', $s);

        // ── @can('permission') / @cannot / @endcan / @endcannot ───────────
        // Delegates to BladeEngine::setCanHandler().
        // Parametrised forms matched before bare forms.
        $s = preg_replace('/@can\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',    '<?php if($__blade->can($1)): ?>',  $s);
        $s = preg_replace('/@cannot\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/', '<?php if(!$__blade->can($1)): ?>', $s);
        $s = preg_replace('/@endcan\b/',    '<?php endif; ?>', $s);
        $s = preg_replace('/@endcannot\b/', '<?php endif; ?>', $s);

        // ── @hasSection('name') / @sectionMissing('name') ─────────────────
        $s = preg_replace(
            '/@hasSection\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            '<?php if($__blade->hasSection($1)): ?>',
            $s
        );
        $s = preg_replace(
            '/@sectionMissing\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            '<?php if(!$__blade->hasSection($1)): ?>',
            $s
        );

        // ── @inject('varName', 'ClassName') ───────────────────────────────
        $s = preg_replace_callback(
            '/@inject\s*\(\s*(\'[^\']*\'|"[^"]*")\s*,\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            function (array $m): string {
                $var   = trim($m[1], '"\'');   // the PHP variable name (no $)
                $class = $m[2];                // quoted class name
                return "<?php \${$var} = \$__blade->inject({$class}, '{$var}'); ?>";
            },
            $s
        );

        // ── HTML attribute helpers ─────────────────────────────────────────
        // These emit the attribute word only when the condition is truthy.
        $s = $this->matchParenthesised('@checked', $s, fn ($expr) => "<?php echo ({$expr}) ? 'checked' : ''; ?>");
        $s = $this->matchParenthesised('@selected', $s, fn ($expr) => "<?php echo ({$expr}) ? 'selected' : ''; ?>");
        $s = $this->matchParenthesised('@disabled', $s, fn ($expr) => "<?php echo ({$expr}) ? 'disabled' : ''; ?>");
        $s = $this->matchParenthesised('@required', $s, fn ($expr) => "<?php echo ({$expr}) ? 'required' : ''; ?>");
        $s = $this->matchParenthesised('@readonly', $s, fn ($expr) => "<?php echo ({$expr}) ? 'readonly' : ''; ?>");

        // ── @class([...]) — conditional CSS class list ────────────────────
        // Delegates to BladeContext::buildClassList().
        // Usage: @class(['active' => $isActive, 'text-red' => $hasError, 'p-4'])
        $s = $this->matchParenthesised('@class', $s, fn ($expr) => "<?php echo \$__blade->buildClassList({$expr}); ?>");

        // ── @style([...]) — conditional inline style list ─────────────────
        $s = $this->matchParenthesised('@style', $s, fn ($expr) => "<?php echo \$__blade->buildStyleList({$expr}); ?>");

        return $s;
    }

    // ═════════════════════════════════════════════════════════════════════
    // Pass 15 — Utilities  @csrf / @method / @json
    // ═════════════════════════════════════════════════════════════════════

    private function compileUtilities(string $s): string
    {
        // @csrf — requires CI4 form helper to be loaded
        $s = preg_replace('/@csrf\b/', '<?php echo csrf_field(); ?>', $s);

        // @method('PUT') — requires CI4 form helper
        $s = preg_replace(
            '/@method\s*\(\s*(\'[^\']*\'|"[^"]*")\s*\)/',
            "<?php echo form_hidden('_method', $1); ?>",
            $s
        );

        // @json($var) — XSS-safe flags always applied
        $s = preg_replace_callback(
            '/@json\s*\((.+?)\)/',
            fn (array $m): string =>
                '<?php echo json_encode(' . $m[1]
                . ', JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE); ?>',
            $s
        );

        return $s;
    }

    // ═════════════════════════════════════════════════════════════════════
    // Pass 16 — Custom directives (registered via BladeEngine::directive())
    // ═════════════════════════════════════════════════════════════════════

    private function compileCustomDirectives(string $s): string
    {
        foreach ($this->customDirectives as $name => $handler) {
            $pattern = '/@' . preg_quote($name, '/') . '\s*(?:(\((?:[^()]+|(?1))*\)))?/s';
            $s = preg_replace_callback(
                $pattern,
                function (array $m) use ($handler): string {
                    $expr = isset($m[1]) ? substr($m[1], 1, -1) : '';
                    return $handler($expr);
                },
                $s
            );
        }
        return $s;
    }

    /**
     * Replace a directive that takes parenthesised arguments, matching balanced parentheses.
     */
    private function matchParenthesised(string $directive, string $s, callable $callback): string
    {
        $output  = '';
        $offset  = 0;
        $len     = strlen($s);
        $pattern = '/' . preg_quote($directive, '/') . '\s*\(/';

        while ($offset < $len) {
            if (preg_match($pattern, $s, $matches, PREG_OFFSET_CAPTURE, $offset)) {
                $startOfMatch = $matches[0][1];
                $lengthOfMatch = strlen($matches[0][0]);
                $startOfExpression = $startOfMatch + $lengthOfMatch - 1; // points to '('

                // Append everything up to the match
                $output .= substr($s, $offset, $startOfMatch - $offset);

                $closingPos = $this->findClosingParenthesis($s, $startOfExpression);

                if ($closingPos === null) {
                    $output .= substr($s, $startOfMatch);
                    break;
                }

                $expr = substr($s, $startOfExpression + 1, $closingPos - $startOfExpression - 1);
                $output .= $callback($expr);

                $offset = $closingPos + 1;
            } else {
                $output .= substr($s, $offset);
                break;
            }
        }

        return $output;
    }

    private function findClosingParenthesis(string $s, int $openPos): ?int
    {
        $len      = strlen($s);
        $depth    = 0;
        $inString = null;
        $escaped  = false;

        for ($i = $openPos; $i < $len; $i++) {
            $char = $s[$i];

            if ($escaped) {
                $escaped = false;
                continue;
            }

            if ($char === '\\') {
                $escaped = true;
                continue;
            }

            if ($inString !== null) {
                if ($char === $inString) {
                    $inString = null;
                }
                continue;
            }

            if ($char === "'" || $char === '"') {
                $inString = $char;
                continue;
            }

            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    // ═════════════════════════════════════════════════════════════════════
    // Pass 17 — Echoes  {!! !!} then {{ }}   (always last)
    // ═════════════════════════════════════════════════════════════════════

    private function compileEchoes(string $s): string
    {
        // Raw (no escaping) — must precede escaped
        $s = preg_replace('/\{!!\s*(.+?)\s*!!\}/s', '<?php echo $1; ?>', $s);
        // Escaped via the dynamic escaper registered on context
        $s = preg_replace('/\{\{\s*(.+?)\s*\}\}/s', '<?php echo $__blade->escape($1); ?>', $s);
        return $s;
    }
}
