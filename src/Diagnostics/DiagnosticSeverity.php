<?php

namespace Helix\Template\Diagnostics;

/**
 * DiagnosticSeverity
 *
 * Represents the severity level of a linter/security/compiler diagnostic.
 */
enum DiagnosticSeverity: string
{
    case Error   = 'error';
    case Warning = 'warning';
    case Info    = 'info';
    case Ignore  = 'ignore';

    public function label(): string
    {
        return match ($this) {
            self::Error   => 'ERROR',
            self::Warning => 'WARNING',
            self::Info    => 'INFO',
            self::Ignore  => 'IGNORE',
        };
    }

    public function isActionable(): bool
    {
        return $this !== self::Ignore;
    }
}
