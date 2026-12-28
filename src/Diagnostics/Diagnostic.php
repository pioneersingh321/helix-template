<?php

namespace Helix\Template\Diagnostics;

/**
 * Diagnostic
 *
 * Unified value object representing a single compiler, linter, or security finding.
 * All rules, security checks, and compiler diagnostics produce this type.
 */
final class Diagnostic
{
    public function __construct(
        /** Error code, e.g. BLD001 */
        public readonly string             $code,
        /** Rule class FQN, e.g. PathTraversalRule::class */
        public readonly string             $rule,
        public readonly DiagnosticSeverity $severity,
        public readonly DiagnosticCategory $category,
        public readonly string             $message,
        public readonly string             $file,
        public readonly int                $line,
        public readonly int                $column      = 0,
        /** Actionable fix suggestion shown in CLI output */
        public readonly string             $suggestion  = '',
        /** Whether an automated fix is possible */
        public readonly bool               $fixable     = false,
        /** Exact source replacement string for blade:lint --fix (empty if not fixable) */
        public readonly string             $replacement = '',
    ) {}

    /**
     * Create a Diagnostic with a severity override.
     */
    public function withSeverity(DiagnosticSeverity $severity): self
    {
        return new self(
            code:        $this->code,
            rule:        $this->rule,
            severity:    $severity,
            category:    $this->category,
            message:     $this->message,
            file:        $this->file,
            line:        $this->line,
            column:      $this->column,
            suggestion:  $this->suggestion,
            fixable:     $this->fixable,
            replacement: $this->replacement,
        );
    }

    public function isError(): bool
    {
        return $this->severity === DiagnosticSeverity::Error;
    }

    public function isWarning(): bool
    {
        return $this->severity === DiagnosticSeverity::Warning;
    }

    public function isIgnored(): bool
    {
        return $this->severity === DiagnosticSeverity::Ignore;
    }

    /**
     * Convert to a legacy array for backward compatibility with existing CLI outputs.
     */
    public function toArray(): array
    {
        return [
            'code'        => $this->code,
            'rule'        => $this->rule,
            'type'        => $this->severity->value,
            'category'    => $this->category->value,
            'message'     => $this->message,
            'file'        => $this->file,
            'line'        => $this->line,
            'column'      => $this->column,
            'suggestion'  => $this->suggestion,
            'fixable'     => $this->fixable,
            'replacement' => $this->replacement,
        ];
    }
}
