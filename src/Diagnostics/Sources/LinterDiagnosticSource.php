<?php

namespace Helix\Template\Diagnostics\Sources;

use Helix\Template\Diagnostics\Diagnostic;
use Helix\Template\Diagnostics\DiagnosticSource;
use Helix\Template\Diagnostics\Linter\BladeLinter;

/**
 * LinterDiagnosticSource
 *
 * Adapts BladeLinter into the DiagnosticSource interface so it can be
 * registered with DiagnosticEngine as one of many detection sources.
 */
class LinterDiagnosticSource implements DiagnosticSource
{
    public function __construct(private readonly BladeLinter $linter) {}

    /**
     * @return Diagnostic[]
     */
    public function collect(string $filePath, array $context = []): array
    {
        return $this->linter->lintFile($filePath);
    }
}
