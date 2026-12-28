<?php

namespace Helix\Template\Compiler;

use Helix\Template\Compiler\AST\NodeVisitor;
use Helix\Template\Compiler\AST\RootNode;
use Helix\Template\Compiler\AST\HtmlNode;
use Helix\Template\Compiler\AST\EchoNode;
use Helix\Template\Compiler\AST\DirectiveNode;
use Helix\Template\Compiler\AST\ComponentNode;
use Helix\Template\Compiler\AST\SlotNode;
use Helix\Template\Compiler\AST\IncludeNode;
use Helix\Template\Compiler\AST\LayoutNode;
use Helix\Template\Compiler\AST\SectionNode;
use Helix\Template\Compiler\AST\StackNode;
use Helix\Template\Compiler\AST\PhpNode;
use Helix\Template\Compiler\AST\CommentNode;
use Helix\Template\Compiler\AST\VerbatimNode;

/**
 * CodeGeneratorVisitor
 *
 * NodeVisitor implementation to compile optimized AST nodes back to clean PHP code.
 */
class CodeGeneratorVisitor implements NodeVisitor
{
    private array $customDirectives = [];
    private int $loopCounter = 0;
    private int $slotCounter = 0;
    private int $onceCounter = 0;

    private array $openTags = [
        'if' => ['endif'],
        'unless' => ['endunless'],
        'isset' => ['endisset'],
        'auth' => ['endauth'],
        'guest' => ['endguest'],
        'can' => ['endcan'],
        'cannot' => ['endcannot'],
        'production' => ['endproduction'],
        'env' => ['endenv'],
        'error' => ['enderror'],
        'once' => ['endonce'],
        'section' => ['endsection', 'stop', 'overwrite', 'show'],
        'push' => ['endpush'],
        'prepend' => ['endprepend'],
        'pushonce' => ['endpushonce'],
        'foreach' => ['endforeach'],
        'forelse' => ['endforelse'],
        'for' => ['endfor'],
        'while' => ['endwhile'],
        'switch' => ['endswitch'],
        'component' => ['endcomponent'],
        'slot' => ['endslot'],
        'fragment' => ['endfragment'],
        'session' => ['endsession'],
        'flash' => ['endflash'],
    ];

    public function __construct(array $customDirectives = [], private readonly string $sourcePath = '')
    {
        $this->customDirectives = $customDirectives;
    }

    public function generate(RootNode $root): string
    {
        $this->loopCounter = 0;
        $this->slotCounter = 0;
        $this->onceCounter = 0;
        return $root->accept($this);
    }

    public function visitRoot(RootNode $node)
    {
        $output = '';
        foreach ($node->children as $child) {
            $output .= $child->accept($this);
        }
        return $output;
    }

    public function visitHtml(HtmlNode $node)
    {
        return $node->content;
    }

    public function visitComment(CommentNode $node)
    {
        return '';
    }

    public function visitVerbatim(VerbatimNode $node)
    {
        // The compiled file is PHP, so a literal "<?php" / "<?=" inside a verbatim
        // block (e.g. a docs page showing PHP) must be emitted as output, not executed.
        return str_replace('<?', "<?php echo '<?'; ?>", $node->content);
    }

    public function visitPhp(PhpNode $node)
    {
        return '<?php /* #line ' . $node->line . ' */' . $node->content . '?>';
    }

    public function visitEcho(EchoNode $node)
    {
        if ($node->escaped) {
            return '<?php echo /* #line ' . $node->line . ' */ $__blade->escape(' . $node->content . '); ?>';
        }
        return '<?php echo /* #line ' . $node->line . ' */ ' . $node->content . '; ?>';
    }

    public function visitDirective(DirectiveNode $node)
    {
        return $this->compileDirectiveHelper($node->name, $node->expression, $node->line, $node->children);
    }

    public function visitComponent(ComponentNode $node)
    {
        $parsed = $this->parseAttributes($node->expression ?? '');
        $ttl = $parsed['ttl'];
        $arrayStr = $parsed['array_str'];

        $n       = $this->slotCounter++;
        $slotVar = '$__slot_' . $n;
        $cpVar   = '$__cp_' . $n;

        // Find child slots in AST to pass them explicitly
        $extraSlotVars = [];
        foreach ($node->children as $child) {
            if ($child instanceof SlotNode) {
                $slotName = 'slot';
                if ($child->name === 'slot') {
                    if ($child->expression !== null && preg_match('/name=["\']([a-zA-Z0-9_-]+)["\']/', $child->expression, $sm)) {
                        $slotName = $sm[1];
                    }
                } elseif (str_starts_with($child->name, 'slot:')) {
                    $slotName = substr($child->name, 5);
                }
                if ($slotName !== 'slot') {
                    $extraSlotVars[$slotName] = '$' . $this->slotVarName($slotName);
                }
            }
        }

        $slotsArrayStr = "'slot' => {$slotVar}";
        foreach ($extraSlotVars as $name => $varName) {
            $slotsArrayStr .= ", '__slot_{$name}' => {$varName}";
        }

        // Tag attributes are evaluated once, into $cpVar, *before* the slot content renders.
        // They are published on the component-data stack while the slot content (and any
        // nested components in it) render, so a nested component can read them via @aware.
        $attrsArrayStr = "array_merge({$cpVar}, [{$slotsArrayStr}])";

        $childrenContent = '';
        foreach ($node->children as $child) {
            $childrenContent .= $child->accept($this);
        }

        // Determine if it is a dynamic-component
        if ($node->name === 'dynamic-component') {
            if (!$node->selfClosing) {
                return "<?php {$cpVar} = {$arrayStr}; \$__blade->pushComponentData({$cpVar}); ob_start(); ?>{$childrenContent}<?php {$slotVar} = ob_get_clean(); \$__blade->popComponentData(); \$__componentParams = {$attrsArrayStr}; \$__compName = \$__componentParams['component'] ?? ''; unset(\$__componentParams['component']); echo \$__blade->getEngine()->renderComponentTag(\$__compName, \$__componentParams, {$ttl}); ?>";
            } else {
                return "<?php \$__componentParams = {$arrayStr}; \$__compName = \$__componentParams['component'] ?? ''; unset(\$__componentParams['component']); echo \$__blade->getEngine()->renderComponentTag(\$__compName, \$__componentParams, {$ttl}); ?>";
            }
        }

        // Standard component tag
        $compNameStr = "'{$node->name}'";

        if (!$node->selfClosing) {
            return "<?php {$cpVar} = {$arrayStr}; \$__blade->pushComponentData({$cpVar}); ob_start(); ?>{$childrenContent}<?php {$slotVar} = ob_get_clean(); \$__blade->popComponentData(); echo \$__blade->getEngine()->renderComponentTag({$compNameStr}, {$attrsArrayStr}, {$ttl}); ?>";
        } else {
            return "<?php echo \$__blade->getEngine()->renderComponentTag({$compNameStr}, {$arrayStr}, {$ttl}); ?>";
        }
    }

    public function visitSlot(SlotNode $node)
    {
        $slotName = 'slot';
        if ($node->name === 'slot') {
            if ($node->expression !== null && preg_match('/name=["\']([a-zA-Z0-9_-]+)["\']/', $node->expression, $sm)) {
                $slotName = $sm[1];
            }
        } elseif (str_starts_with($node->name, 'slot:')) {
            $slotName = substr($node->name, 5);
        }

        $childrenContent = '';
        foreach ($node->children as $child) {
            $childrenContent .= $child->accept($this);
        }

        if ($slotName === 'slot') {
            return "<?php ob_start(); ?>{$childrenContent}<?php \${$slotName} = ob_get_clean(); ?>";
        }

        $varName = $this->slotVarName($slotName);
        return "<?php ob_start(); ?>{$childrenContent}<?php \${$varName} = ob_get_clean(); ?>";
    }

    private function slotVarName(string $slotName): string
    {
        return '__namedslot_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $slotName);
    }

    private function parseAttributes(string $rawAttrs): array
    {
        preg_match_all(
            '/(?:\s+|^)(:\??[a-zA-Z0-9_-]+|[a-zA-Z0-9_-]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>\/]+)))?/s',
            $rawAttrs,
            $matches,
            PREG_SET_ORDER
        );

        $pairs = [];
        $ttl   = 0;

        foreach ($matches as $match) {
            $key = $match[1];
            
            $value = null;
            if (isset($match[2]) && $match[2] !== '') {
                $value = $match[2];
            } elseif (isset($match[3]) && $match[3] !== '') {
                $value = $match[3];
            } elseif (isset($match[4]) && $match[4] !== '') {
                $value = $match[4];
            }

            if ($key === 'ttl') {
                $ttl = ($value !== null) ? (int) $value : 0;
                continue;
            }

            if ($value === null) {
                $pairs[] = "'{$key}' => true";
            } else {
                if (str_starts_with($key, ':')) {
                    $cleanKey = ltrim($key, ':');
                    $value   = rtrim(trim($value), ';');
                    $pairs[] = "'{$cleanKey}' => {$value}";
                } else {
                    $escapedValue = addcslashes($value, "'\\");
                    $pairs[] = "'{$key}' => '{$escapedValue}'";
                }
            }
        }

        return [
            'array_str' => '[' . implode(', ', $pairs) . ']',
            'ttl'       => $ttl,
        ];
    }

    public function visitInclude(IncludeNode $node)
    {
        return $this->compileDirectiveHelper($node->type, $node->expression, $node->line, $node->children);
    }

    public function visitLayout(LayoutNode $node)
    {
        return $this->compileDirectiveHelper($node->type, $node->expression, $node->line, $node->children);
    }

    public function visitSection(SectionNode $node)
    {
        return $this->compileDirectiveHelper($node->type, $node->expression, $node->line, $node->children);
    }

    public function visitStack(StackNode $node)
    {
        return $this->compileDirectiveHelper($node->type, $node->expression, $node->line, $node->children);
    }

    /**
     * Split "cond, 'view', [...]" at the first comma that is not nested inside
     * quotes, brackets or parentheses. Returns [first, rest] (both trimmed) or null.
     *
     * @return array{0: string, 1: string}|null
     */
    private function splitFirstArgument(string $expr): ?array
    {
        $depth = 0;
        $quote = null;
        $len   = strlen($expr);

        for ($i = 0; $i < $len; $i++) {
            $c = $expr[$i];

            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($c === "'" || $c === '"') {
                $quote = $c;
            } elseif ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $first = trim(substr($expr, 0, $i));
                $rest  = trim(substr($expr, $i + 1));

                return ($first !== '' && $rest !== '') ? [$first, $rest] : null;
            }
        }

        return null;
    }

    private function compileDirectiveHelper(string $name, ?string $expr, int $line, array $children): string
    {
        // Check custom directives
        if (isset($this->customDirectives[$name])) {
            $handler = $this->customDirectives[$name];
            $res = (string) $handler($expr ?? '');
            if (str_starts_with(trim($res), '<?php') || str_starts_with(trim($res), '<?')) {
                return preg_replace('/^<\?php/i', '<?php /* #line ' . $line . ' */', trim($res), 1);
            }
            return '<?php /* #line ' . $line . ' */ echo ' . $res . '; ?>';
        }

        $php = '';

        switch ($name) {
            case 'if':
                $php = "if({$expr}):";
                break;
            case 'elseif':
                $php = "elseif({$expr}):";
                break;
            case 'else':
                $php = "else:";
                break;
            case 'endif':
                $php = "endif;";
                break;
            case 'unless':
                $php = "if(!({$expr})):";
                break;
            case 'endunless':
                $php = "endif;";
                break;
            case 'isset':
                $php = "if(isset({$expr})):";
                break;
            case 'endisset':
                $php = "endif;";
                break;
            case 'auth':
                $php = $expr ? "if(auth()->hasRole({$expr})):" : "if(auth()->isLoggedIn()):";
                break;
            case 'endauth':
                $php = "endif;";
                break;
            case 'guest':
                $php = $expr ? "if(!auth()->hasRole({$expr})):" : "if(!auth()->isLoggedIn()):";
                break;
            case 'endguest':
                $php = "endif;";
                break;
            case 'extends':
                $php = "\$__blade->extend({$expr});";
                break;
            case 'yield':
                if (preg_match('/^\s*(\'[^\']*\'|"[^"]*")\s*(?:,\s*(.+))?$/s', $expr, $m)) {
                    $default = (isset($m[2]) && $m[2] !== '') ? trim($m[2]) : "''";
                    $php = "echo \$__blade->yieldSection({$m[1]}, {$default});";
                } else {
                    $php = "echo \$__blade->yieldSection({$expr});";
                }
                break;
            case 'section':
                if (preg_match('/^\s*(\'[^\']*\'|"[^"]*")\s*,\s*(.+)$/s', $expr, $m)) {
                    $php = "\$__blade->startSection({$m[1]}); ob_start(); echo {$m[2]}; \$__blade->stopSection(ob_get_clean());";
                } else {
                    $php = "\$__blade->startSection({$expr}); ob_start();";
                }
                break;
            case 'endsection':
            case 'stop':
                $php = "\$__blade->stopSection(ob_get_clean());";
                break;
            case 'overwrite':
                $php = "\$__blade->stopSection(ob_get_clean(), true);";
                break;
            case 'show':
                $php = "echo \$__blade->showSection();";
                break;
            case 'parent':
                $php = "echo \$__blade->parentPlaceholder();";
                break;
            case 'pushonce':
                if (preg_match('/^\s*(\'[^\']*\'|"[^"]*")\s*,\s*(\'[^\']*\'|"[^"]*")/s', $expr, $m)) {
                    $php = "if(\$__blade->once({$m[2]})): \$__stackNames[] = {$m[1]}; ob_start();";
                } else {
                    $php = "if(\$__blade->once('once_stack')): \$__stackNames[] = {$expr}; ob_start();";
                }
                break;
            case 'endpushonce':
                $php = "\$__blade->push(array_pop(\$__stackNames), ob_get_clean()); endif;";
                break;
            case 'push':
            case 'prepend':
                $php = "\$__stackNames[] = {$expr}; ob_start();";
                break;
            case 'endpush':
                $php = "\$__blade->push(array_pop(\$__stackNames), ob_get_clean());";
                break;
            case 'endprepend':
                $php = "\$__blade->push(array_pop(\$__stackNames), ob_get_clean(), true);";
                break;
            case 'stack':
                $php = "echo \$__blade->renderStack({$expr});";
                break;
            case 'include':
                $php = "echo \$__blade->includeView(\$__data, {$expr});";
                break;
            case 'includeIf':
                $php = "echo \$__blade->includeViewIf(\$__data, {$expr});";
                break;
            case 'includeWhen':
                if ($expr !== null && ($parts = $this->splitFirstArgument($expr)) !== null) {
                    $php = "if({$parts[0]}): echo \$__blade->includeViewIf(\$__data, {$parts[1]}); endif;";
                }
                break;
            case 'includeUnless':
                if ($expr !== null && ($parts = $this->splitFirstArgument($expr)) !== null) {
                    $php = "if(!({$parts[0]})): echo \$__blade->includeViewIf(\$__data, {$parts[1]}); endif;";
                }
                break;
            case 'includeFirst':
                $php = "echo \$__blade->includeFirst(\$__data, {$expr});";
                break;
            case 'each':
                // @each('view', $items, 'itemVar', 'empty-view' | 'raw|text')
                if ($expr !== null && trim($expr) !== '') {
                    $php = "echo \$__blade->renderEach(\$__data, {$expr});";
                }
                break;
            case 'fragment':
                $fragExpr = ($expr !== null && trim($expr) !== '') ? $expr : "''";
                $php = "\$__blade->startFragment({$fragExpr}); ob_start();";
                break;
            case 'endfragment':
                $php = "echo \$__blade->endFragment(ob_get_clean());";
                break;
            case 'session':
                if ($expr !== null && trim($expr) !== '') {
                    $php = "if(\$__blade->hasSession({$expr})): \$value = \$__blade->session({$expr});";
                } else {
                    $php = "if(false):"; // keeps the matching @endsession balanced
                }
                break;
            case 'flash':
                if ($expr !== null && trim($expr) !== '') {
                    $php = "if(\$__blade->hasFlash({$expr})): \$message = \$__blade->flash({$expr});";
                } else {
                    $php = "if(false):";
                }
                break;
            case 'endsession':
                $php = "unset(\$value); endif;";
                break;
            case 'endflash':
                $php = "unset(\$message); endif;";
                break;
            case 'lang':
                if ($expr !== null && trim($expr) !== '') {
                    $php = "echo \$__blade->escape(\$__blade->translate({$expr}));";
                }
                break;
            case 'choice':
                if ($expr !== null && trim($expr) !== '') {
                    $php = "echo \$__blade->escape(\$__blade->choice({$expr}));";
                }
                break;
            case 'aware':
                if ($expr !== null && trim($expr) !== '') {
                    $php = "extract(\$__blade->aware({$expr}, \$__data));";
                }
                break;
            case 'foreach':
                if (preg_match('/^(.+?)\s+as\s+(.+?)$/is', $expr, $m)) {
                    $n = $this->loopCounter++;
                    $items = trim($m[1]);
                    $var = trim($m[2]);
                    $php = "\$__loop_{$n} = {$items}; \$__blade->pushLoop(\$__loop_{$n}); foreach(\$__loop_{$n} as {$var}): \$loop = \$__blade->tickLoop();";
                } else {
                    $php = "foreach({$expr}):";
                }
                break;
            case 'endforeach':
                $php = "endforeach; \$loop = \$__blade->popLoop();";
                break;
            case 'forelse':
                if (preg_match('/^(.+?)\s+as\s+(.+?)$/is', $expr, $m)) {
                    $n = $this->loopCounter++;
                    $items = trim($m[1]);
                    $var = trim($m[2]);
                    $php = "\$__loop_{$n} = {$items}; \$__blade->pushLoop(\$__loop_{$n}); if(!empty(\$__loop_{$n})): foreach(\$__loop_{$n} as {$var}): \$loop = \$__blade->tickLoop();";
                } else {
                    $php = "if({$expr}):";
                }
                break;
            case 'empty':
                $php = "endforeach; \$loop = \$__blade->popLoop(); else:";
                break;
            case 'endforelse':
                $php = "endif;";
                break;
            case 'for':
                $php = "for({$expr}):";
                break;
            case 'endfor':
                $php = "endfor;";
                break;
            case 'while':
                $php = "while({$expr}):";
                break;
            case 'endwhile':
                $php = "endwhile;";
                break;
            case 'break':
                $php = $expr ? "if({$expr}) break;" : "break;";
                break;
            case 'continue':
                $php = $expr ? "if({$expr}) continue;" : "continue;";
                break;
            case 'switch':
                $php = "switch({$expr}):";
                break;
            case 'case':
                $php = "case {$expr}:";
                break;
            case 'default':
                $php = "default:";
                break;
            case 'endswitch':
                $php = "endswitch;";
                break;
            case 'once':
                $key = md5($this->sourcePath . ':' . $line . ':' . $this->onceCounter++);
                $php = "if(\$__blade->once('{$key}')):";
                break;
            case 'endonce':
                $php = "endif;";
                break;
            case 'set':
                $php = "{$expr};";
                break;
            case 'unset':
                $php = "unset({$expr});";
                break;
            case 'dump':
                $php = "if(ENVIRONMENT !== 'production'): var_dump({$expr}); endif;";
                break;
            case 'dd':
                $php = "if(ENVIRONMENT !== 'production'): var_dump({$expr}); exit(1); endif;";
                break;
            case 'env':
                $php = "if(in_array(ENVIRONMENT, [{$expr}], true)):";
                break;
            case 'endenv':
                $php = "endif;";
                break;
            case 'production':
                $php = "if(ENVIRONMENT === 'production'):";
                break;
            case 'endproduction':
                $php = "endif;";
                break;
            case 'error':
                $php = "if(\$__blade->hasError({$expr})): \$message = \$__blade->getError({$expr});";
                break;
            case 'enderror':
                $php = "unset(\$message); endif;";
                break;
            case 'can':
                $php = "if(\$__blade->can({$expr})):";
                break;
            case 'cannot':
                $php = "if(!\$__blade->can({$expr})):";
                break;
            case 'endcan':
            case 'endcannot':
                $php = "endif;";
                break;
            case 'hasSection':
                $secExpr = ($expr !== null && trim($expr) !== '') ? $expr : "''";
                $php = "if(\$__blade->hasSection({$secExpr})):";
                break;
            case 'sectionMissing':
                $secExpr = ($expr !== null && trim($expr) !== '') ? $expr : "''";
                $php = "if(!\$__blade->hasSection({$secExpr})):";
                break;
            case 'inject':
                if ($expr !== null && preg_match('/^\s*(\'[^\']*\'|"[^"]*")\s*,\s*(\'[^\']*\'|"[^"]*")/s', $expr, $m)) {
                    $var = trim($m[1], '"\'');
                    $class = $m[2];
                    $php = "\${$var} = \$__blade->inject({$class}, '{$var}');";
                }
                break;
            case 'checked':
                $cond = ($expr !== null && trim($expr) !== '') ? "({$expr})" : 'true';
                return "<?php /* #line {$line} */ echo {$cond} ? 'checked' : ''; ?>";
            case 'selected':
                $cond = ($expr !== null && trim($expr) !== '') ? "({$expr})" : 'true';
                return "<?php /* #line {$line} */ echo {$cond} ? 'selected' : ''; ?>";
            case 'disabled':
                $cond = ($expr !== null && trim($expr) !== '') ? "({$expr})" : 'true';
                return "<?php /* #line {$line} */ echo {$cond} ? 'disabled' : ''; ?>";
            case 'required':
                $cond = ($expr !== null && trim($expr) !== '') ? "({$expr})" : 'true';
                return "<?php /* #line {$line} */ echo {$cond} ? 'required' : ''; ?>";
            case 'readonly':
                $cond = ($expr !== null && trim($expr) !== '') ? "({$expr})" : 'true';
                return "<?php /* #line {$line} */ echo {$cond} ? 'readonly' : ''; ?>";
            case 'class':
                $classExpr = ($expr !== null && trim($expr) !== '') ? $expr : '[]';
                $php = "echo \$__blade->buildClassList({$classExpr});";
                break;
            case 'style':
                $styleExpr = ($expr !== null && trim($expr) !== '') ? $expr : '[]';
                $php = "echo \$__blade->buildStyleList({$styleExpr});";
                break;
            case 'csrf':
                $php = "echo csrf_field();";
                break;
            case 'method':
                $methodExpr = ($expr !== null && trim($expr) !== '') ? $expr : "'POST'";
                $php = "echo form_hidden('_method', {$methodExpr});";
                break;
            case 'json':
                $jsonExpr = ($expr !== null && trim($expr) !== '') ? $expr : 'null';
                $php = "echo json_encode({$jsonExpr}, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE);";
                break;
            case 'component':
                $php = "\$__blade->startComponent({$expr}); ob_start();";
                break;
            case 'slot':
                $php = "\$__blade->slot({$expr}); ob_start();";
                break;
            case 'slots':
                $php = "/* @slots {$expr} */";
                break;
            case 'props':
                if ($expr !== null && trim($expr) !== '') {
                    // Applies defaults for declared props and strips them from $attributes.
                    $php = "extract(\$__blade->resolveProps({$expr}, \$__data));";
                } else {
                    $php = "/* @props */";
                }
                break;
        }

        if ($php === '') {
            $rawExpr = ($expr !== null) ? '(' . $expr . ')' : '';
            $code = '@' . $name . $rawExpr;
        } else {
            $code = '<?php /* #line ' . $line . ' */ ' . $php . ' ?>';
        }

        foreach ($children as $child) {
            $code .= $child->accept($this);
        }

        $isInlineSection = ($name === 'section' && $expr !== null && str_contains($expr, ','));

        if (isset($this->openTags[$name]) && ! $isInlineSection) {
            $closePhp = '';
            switch ($name) {
                case 'if':
                case 'unless':
                case 'isset':
                case 'auth':
                case 'guest':
                case 'env':
                case 'production':
                case 'can':
                case 'cannot':
                case 'hasSection':
                case 'sectionMissing':
                case 'once':
                    $closePhp = 'endif;';
                    break;
                case 'section':
                    $closePhp = '$__blade->stopSection(ob_get_clean());';
                    break;
                case 'push':
                case 'prepend':
                    $closePhp = '$__blade->push(array_pop($__stackNames), ob_get_clean());';
                    break;
                case 'pushonce':
                    $closePhp = '$__blade->push(array_pop($__stackNames), ob_get_clean()); endif;';
                    break;
                case 'foreach':
                    $closePhp = 'endforeach; $loop = $__blade->popLoop();';
                    break;
                case 'forelse':
                    $closePhp = 'endif;';
                    break;
                case 'for':
                    $closePhp = 'endfor;';
                    break;
                case 'while':
                    $closePhp = 'endwhile;';
                    break;
                case 'switch':
                    $closePhp = 'endswitch;';
                    break;
                case 'error':
                case 'flash':
                    $closePhp = 'unset($message); endif;';
                    break;
                case 'session':
                    $closePhp = 'unset($value); endif;';
                    break;
                case 'fragment':
                    $closePhp = 'echo $__blade->endFragment(ob_get_clean());';
                    break;
                case 'component':
                    $closePhp = 'echo $__blade->renderComponent(ob_get_clean());';
                    break;
                case 'slot':
                    $closePhp = '$__blade->endSlot();';
                    break;
            }
            if ($closePhp !== '') {
                $code .= '<?php /* #line ' . $line . ' */ ' . $closePhp . ' ?>';
            }
        }

        return $code;
    }
}
