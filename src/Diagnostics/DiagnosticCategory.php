<?php

namespace Helix\Template\Diagnostics;

/**
 * DiagnosticCategory
 *
 * Represents the category of a linter/security/compiler diagnostic.
 * Used for filtering via blade:lint --category=security.
 */
enum DiagnosticCategory: string
{
    case Security      = 'security';
    case Compiler      = 'compiler';
    case Runtime       = 'runtime';
    case Performance   = 'performance';
    case Components    = 'components';
    case Style         = 'style';
    case Compatibility = 'compatibility';
}
