<?php

namespace Helix\Template\Diagnostics;

use RuntimeException;

/**
 * DiagnosticThresholdException
 *
 * Thrown by DiagnosticEngine when collected diagnostics contain findings
 * at or above the configured severity threshold.
 */
class DiagnosticThresholdException extends RuntimeException
{
    /** @var Diagnostic[] */
    private array $diagnostics;

    /**
     * @param Diagnostic[] $diagnostics All diagnostics that triggered the threshold.
     */
    public function __construct(array $diagnostics, DiagnosticSeverity $threshold)
    {
        $this->diagnostics = $diagnostics;
        $count = count($diagnostics);
        parent::__construct(
            "DiagnosticEngine threshold [{$threshold->value}] exceeded: {$count} diagnostic(s) at or above threshold."
        );
    }

    /** @return Diagnostic[] */
    public function getDiagnostics(): array
    {
        return $this->diagnostics;
    }
}
