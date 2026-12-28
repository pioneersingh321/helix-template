<?php

namespace Helix\Template\Compiler;

/**
 * Lexer
 *
 * Tokenizes Blade templates into a stream of Token objects.
 */
class Lexer
{
    /**
     * Tokenize the Blade source code.
     *
     * @return array<Token>
     */
    public function tokenize(string $source): array
    {
        $tokens = [];
        $offset = 0;
        $len = strlen($source);

        // Build a line-offset mapping
        $lines = explode("\n", $source);
        $lineStarts = [];
        $currentOffset = 0;
        foreach ($lines as $i => $lineText) {
            $lineStarts[] = [
                'line' => $i + 1,
                'start' => $currentOffset,
                'end' => $currentOffset + strlen($lineText) + 1
            ];
            $currentOffset += strlen($lineText) + 1;
        }

        // Helper to resolve (line, column) from offset
        $resolveLocation = function (int $charOffset) use ($lineStarts) {
            foreach ($lineStarts as $l) {
                if ($charOffset >= $l['start'] && $charOffset < $l['end']) {
                    return [
                        'line' => $l['line'],
                        'column' => $charOffset - $l['start'] + 1
                    ];
                }
            }
            $last = end($lineStarts);
            return [
                'line' => $last ? $last['line'] : 1,
                'column' => $last ? max(1, $charOffset - $last['start'] + 1) : 1
            ];
        };

        // Combined pattern for Blade tokens
        $pattern = '/(?P<comment>\{\{--.*?--\}\})'
                 . '|(?P<verbatim>@verbatim.*?@endverbatim)'
                 . '|(?P<php>@php.*?@endphp)'
                 . '|(?P<escaped_echo_raw>@\{!!.*?!!\})'
                 . '|(?P<escaped_echo_escaped>@\{\{.*?\}\})'
                 . '|(?P<echo_raw>\{!!.*?!!\})'
                 . '|(?P<echo_escaped>\{\{.*?\}\})'
                 . '|(?P<comp_self_close>\<x-(?P<csc_name>[a-zA-Z0-9\-\:]+)\s*(?P<csc_attrs>(?:[^"\'\/>]|"[^"]*"|\'[^\']*\'|\/(?!>))*)\s*\/>)'
                 . '|(?P<comp_open>\<x-(?P<co_name>[a-zA-Z0-9\-\:]+)\s*(?P<co_attrs>(?:[^"\'>]|"[^"]*"|\'[^\']*\')*)\>)'
                 . '|(?P<comp_close>\<\/x-(?P<cc_name>[a-zA-Z0-9\-\:]+)\>)'
                 . '|(?P<directive>(?<!@)@(?P<name>[a-zA-Z0-9_:]+)(?:\s*(?P<expr>\((?:[^()]+|(?&expr))*\)))?)/is';

        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            $matchOffset = $match[0][1];
            $matchText = $match[0][0];

            // 1. Capture HTML/Text before the match
            if ($matchOffset > $offset) {
                $htmlText = substr($source, $offset, $matchOffset - $offset);
                $loc = $resolveLocation($offset);
                $tokens[] = new Token(TokenType::HTML, $htmlText, $loc['line'], $loc['column'], $offset);
            }

            // 2. Determine match type and push token
            $loc = $resolveLocation($matchOffset);

            if (isset($match['comment']) && $match['comment'][1] !== -1) {
                $tokens[] = new Token(TokenType::COMMENT, $matchText, $loc['line'], $loc['column'], $matchOffset);
            } elseif (isset($match['verbatim']) && $match['verbatim'][1] !== -1) {
                $val = substr($matchText, 9, -12);
                $tokens[] = new Token(TokenType::VERBATIM, $val, $loc['line'], $loc['column'], $matchOffset);
            } elseif (isset($match['php']) && $match['php'][1] !== -1) {
                $val = substr($matchText, 4, -7);
                $tokens[] = new Token(TokenType::PHP_BLOCK, $val, $loc['line'], $loc['column'], $matchOffset);
            } elseif (isset($match['escaped_echo_raw']) && $match['escaped_echo_raw'][1] !== -1) {
                $val = substr($matchText, 1);
                $tokens[] = new Token(TokenType::HTML, $val, $loc['line'], $loc['column'], $matchOffset);
            } elseif (isset($match['escaped_echo_escaped']) && $match['escaped_echo_escaped'][1] !== -1) {
                $val = substr($matchText, 1);
                $tokens[] = new Token(TokenType::HTML, $val, $loc['line'], $loc['column'], $matchOffset);
            } elseif (isset($match['echo_raw']) && $match['echo_raw'][1] !== -1) {
                $val = substr($matchText, 3, -3);
                $tokens[] = new Token(TokenType::ECHO_RAW, $val, $loc['line'], $loc['column'], $matchOffset);
            } elseif (isset($match['echo_escaped']) && $match['echo_escaped'][1] !== -1) {
                $val = substr($matchText, 2, -2);
                $tokens[] = new Token(TokenType::ECHO_ESCAPED, $val, $loc['line'], $loc['column'], $matchOffset);
            } elseif (isset($match['comp_self_close']) && $match['comp_self_close'][1] !== -1) {
                $name = $match['csc_name'][0];
                $attrs = isset($match['csc_attrs']) && $match['csc_attrs'][1] !== -1 ? trim($match['csc_attrs'][0]) : '';
                $tokens[] = new Token(TokenType::COMPONENT_SELF_CLOSING, $matchText, $loc['line'], $loc['column'], $matchOffset, null, null, $name, $attrs);
            } elseif (isset($match['comp_open']) && $match['comp_open'][1] !== -1) {
                $name = $match['co_name'][0];
                $attrs = isset($match['co_attrs']) && $match['co_attrs'][1] !== -1 ? trim($match['co_attrs'][0]) : '';
                $tokens[] = new Token(TokenType::COMPONENT_OPEN, $matchText, $loc['line'], $loc['column'], $matchOffset, null, null, $name, $attrs);
            } elseif (isset($match['comp_close']) && $match['comp_close'][1] !== -1) {
                $name = $match['cc_name'][0];
                $tokens[] = new Token(TokenType::COMPONENT_CLOSE, $matchText, $loc['line'], $loc['column'], $matchOffset, null, null, $name);
            } elseif (isset($match['directive']) && $match['directive'][1] !== -1) {
                $name = $match['name'][0];
                $expr = isset($match['expr']) && $match['expr'][1] !== -1 ? substr($match['expr'][0], 1, -1) : null;
                $tokens[] = new Token(TokenType::DIRECTIVE, $matchText, $loc['line'], $loc['column'], $matchOffset, $name, $expr);
            }

            $offset = $matchOffset + strlen($matchText);
        }

        // Capture remaining HTML at the end
        if ($offset < $len) {
            $htmlText = substr($source, $offset);
            $loc = $resolveLocation($offset);
            $tokens[] = new Token(TokenType::HTML, $htmlText, $loc['line'], $loc['column'], $offset);
        }

        return $tokens;
    }
}
