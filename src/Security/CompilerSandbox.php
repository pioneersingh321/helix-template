<?php

namespace Helix\Template\Security;

use Helix\Template\Compiler\AST\ASTNode;
use Helix\Template\Compiler\AST\ComponentNode;
use Helix\Template\Compiler\AST\DirectiveNode;
use Helix\Template\Compiler\AST\EchoNode;
use Helix\Template\Compiler\AST\IncludeNode;
use Helix\Template\Compiler\AST\LayoutNode;
use Helix\Template\Compiler\AST\PhpNode;
use Helix\Template\Compiler\AST\SectionNode;
use Helix\Template\Compiler\AST\StackNode;
use Helix\Template\Exceptions\SecurityException;

/**
 * CompilerSandbox
 *
 * Enforces strict sandbox compilation policies:
 * 1. Disallows raw @php / <?php blocks when sandboxMode is true.
 * 2. Scans code expressions for dangerous PHP execution functions.
 */
class CompilerSandbox
{
    private static array $dangerousFunctions = [
        'exec', 'system', 'shell_exec', 'passthru', 'eval',
        'proc_open', 'popen', 'proc_close', 'proc_get_status', 'proc_nice', 'proc_terminate',
        'pcntl_exec', 'pcntl_fork', 'pcntl_signal',
        'base64_decode', 'assert', 'unserialize',
        'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array',
        'create_function',
        'file_get_contents', 'file_put_contents', 'unlink', 'copy', 'rename', 'rmdir', 'mkdir',
        'chmod', 'chown', 'touch', 'fopen', 'readfile', 'fpassthru',
        'putenv', 'ini_set', 'dl', 'phpinfo', 'extract',
        'ReflectionFunction', 'ReflectionMethod', 'ReflectionClass'
    ];

    /**
     * Functions rejected when called, but allowed as plain string literals
     * (e.g. @section('header') must keep working).
     */
    private static array $dangerousCalls = [
        'array_map', 'array_filter', 'array_walk', 'array_walk_recursive', 'array_reduce',
        'usort', 'uasort', 'uksort', 'iterator_apply', 'preg_replace_callback',
        'register_shutdown_function', 'set_error_handler', 'set_exception_handler',
        'service', 'model', 'env', 'getenv', 'file', 'scandir', 'glob',
        'highlight_file', 'show_source', 'error_log', 'ob_start', 'header',
        'fwrite', 'fputs', 'symlink', 'link', 'mail', 'curl_exec',
    ];

    private static array $superGlobals = [
        '$_SERVER', '$_ENV', '$_GET', '$_POST', '$_COOKIE',
        '$_FILES', '$_REQUEST', '$_SESSION', '$GLOBALS',
    ];

    /**
     * Inspect an AST tree against sandbox policies.
     *
     * @throws SecurityException
     */
    public static function validateAST(ASTNode $node): void
    {
        if ($node instanceof PhpNode || ($node instanceof DirectiveNode && $node->name === 'php')) {
            throw new SecurityException("Sandbox violation: Raw PHP blocks are disallowed in sandbox mode.");
        }

        if (
            $node instanceof DirectiveNode
            || $node instanceof IncludeNode
            || $node instanceof LayoutNode
            || $node instanceof SectionNode
            || $node instanceof StackNode
        ) {
            self::validateExpression($node->expression);
        }

        if ($node instanceof EchoNode) {
            self::validateExpression($node->content);
        }

        if ($node instanceof ComponentNode) {
            foreach ($node->props as $prop) {
                if ($prop['dynamic']) {
                    self::validateExpression($prop['value']);
                }
            }
        }

        foreach ($node->getChildren() as $child) {
            self::validateAST($child);
        }
    }

    /**
     * Verify a directive name against configured directive whitelist if specified.
     *
     * @throws SecurityException
     */
    public static function validateDirectiveWhitelist(string $name, array $whitelist): void
    {
        if (! empty($whitelist) && ! in_array($name, $whitelist, true)) {
            throw new SecurityException("Security violation: Directive '@{$name}' is not in allowed directive whitelist.");
        }
    }

    /**
     * Inspect expression code strings for dangerous function calls, dynamic calls, and shell execution.
     *
     * @throws SecurityException
     */
    public static function validateExpression(?string $code): void
    {
        $trimmed = trim($code ?? '');
        if ($trimmed === '') {
            return;
        }

        // 1. Check for backtick shell-exec operator
        if (str_contains($trimmed, '`')) {
            throw new SecurityException("Sandbox violation: Backtick shell execution operator is prohibited.");
        }

        // 2. Tokenize PHP expression. TOKEN_PARSE is deliberately not used: directive
        // expressions such as "$items as $item" are not standalone valid PHP.
        $tokens = token_get_all("<?php " . $trimmed . ";");

        // Filter out open tag and trailing semicolon
        if (isset($tokens[0]) && is_array($tokens[0]) && $tokens[0][0] === T_OPEN_TAG) {
            array_shift($tokens);
        }

        $nonWhitespaceTokens = [];
        foreach ($tokens as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $nonWhitespaceTokens[] = $token;
        }

        $tokenCount = count($nonWhitespaceTokens);

        for ($i = 0; $i < $tokenCount; $i++) {
            $token = $nonWhitespaceTokens[$i];
            $nextToken = $nonWhitespaceTokens[$i + 1] ?? null;

            // Disallow language execution constructs
            if (is_array($token)) {
                $tokenType = $token[0];
                $tokenText = $token[1];

                if ($tokenType === T_DOUBLE_COLON) {
                    throw new SecurityException("Sandbox violation: Static access and static calls ('::') are prohibited in sandbox mode.");
                }

                if ($tokenType === T_NEW) {
                    throw new SecurityException("Sandbox violation: Object instantiation ('new') is prohibited in sandbox mode.");
                }

                if ($tokenType === T_CLOSE_TAG) {
                    throw new SecurityException("Sandbox violation: PHP close tag inside an expression is prohibited.");
                }

                if ($tokenType === T_VARIABLE && in_array($tokenText, self::$superGlobals, true)) {
                    throw new SecurityException("Sandbox violation: Access to superglobal '{$tokenText}' is prohibited.");
                }

                // Adjacent string literals joined with '.' can assemble a function name ('sys'.'tem')
                if (
                    $tokenType === T_CONSTANT_ENCAPSED_STRING
                    && $nextToken === '.'
                    && is_array($nonWhitespaceTokens[$i + 2] ?? null)
                    && $nonWhitespaceTokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING
                ) {
                    throw new SecurityException("Sandbox violation: Concatenating string literals is prohibited in sandbox mode.");
                }

                if (in_array($tokenType, [T_EVAL, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EXIT], true)) {
                    throw new SecurityException("Sandbox violation: Language construct '{$tokenText}' is prohibited in sandbox mode.");
                }

                // Check function calls: T_STRING / T_NAME_QUALIFIED / T_NAME_FULLY_QUALIFIED followed by '('
                if (in_array($tokenType, [T_STRING, defined('T_NAME_QUALIFIED') ? T_NAME_QUALIFIED : -1, defined('T_NAME_FULLY_QUALIFIED') ? T_NAME_FULLY_QUALIFIED : -1], true)) {
                    $funcName = ltrim($tokenText, '\\');
                    if ($nextToken === '(') {
                        foreach (array_merge(self::$dangerousFunctions, self::$dangerousCalls) as $dangerous) {
                            if (strcasecmp($funcName, $dangerous) === 0) {
                                throw new SecurityException("Sandbox violation: Invocation of restricted function '{$funcName}()' is prohibited.");
                            }
                        }
                    }
                }

                // Disallow variable functions e.g. $func(...)
                if ($tokenType === T_VARIABLE && $nextToken === '(') {
                    throw new SecurityException("Sandbox violation: Variable/dynamic function invocation '{$tokenText}()' is prohibited.");
                }

                // Check string literals passed as arguments for dangerous function names
                if ($tokenType === T_CONSTANT_ENCAPSED_STRING) {
                    $strVal = trim($tokenText, "'\"");
                    foreach (self::$dangerousFunctions as $dangerous) {
                        if (strcasecmp($strVal, $dangerous) === 0) {
                            throw new SecurityException("Sandbox violation: Restricted function name string '{$strVal}' detected.");
                        }
                    }
                }
            } elseif ($token === ')' && $nextToken === '(') {
                // Dynamic IIFE call e.g. ($fn)()
                throw new SecurityException("Sandbox violation: Dynamic expression invocation is prohibited.");
            }
        }
    }
}
