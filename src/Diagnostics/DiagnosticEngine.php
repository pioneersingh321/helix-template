<?php

namespace Helix\Template\Diagnostics;

/**
 * DiagnosticEngine
 *
 * Central coordinator that separates detection from policy.
 *
 * Sources (Linter, Compiler, Security, Runtime) produce Diagnostic[].
 * The engine applies:
 *   - Per-rule severity overrides (PHPStan-style rule_config)
 *   - A global threshold that throws DiagnosticThresholdException
 *     if any diagnostic meets or exceeds the configured severity level.
 *
 * CLI tools can call collect() and handle the exception to produce --fail-on=error behaviour.
 */
class DiagnosticEngine
{
    /** @var DiagnosticSource[] */
    private array $sources = [];

    /**
     * Per-rule severity overrides.
     * @var array<class-string, DiagnosticSeverity>
     */
    private array $policy = [];

    /** Threshold above which DiagnosticThresholdException is thrown. Null = never throw. */
    private ?DiagnosticSeverity $threshold = null;

    public function addSource(DiagnosticSource $source): void
    {
        $this->sources[] = $source;
    }

    /**
     * Configure per-rule severity overrides.
     *
     * @param array<class-string, DiagnosticSeverity|string> $ruleConfig
     */
    public function setPolicy(array $ruleConfig): void
    {
        foreach ($ruleConfig as $rule => $severity) {
            $this->policy[$rule] = is_string($severity)
                ? DiagnosticSeverity::from($severity)
                : $severity;
        }
    }

    /**
     * Set the severity level at which DiagnosticThresholdException is thrown.
     * Only Error and Warning levels make practical sense.
     */
    public function setThreshold(DiagnosticSeverity $threshold): void
    {
        $this->threshold = $threshold;
    }

    /**
     * Collect diagnostics from all registered sources, apply policy, and optionally throw.
     *
     * @param  array<string, mixed> $context  Optional context forwarded to each source.
     * @return Diagnostic[]  All non-ignored diagnostics after policy is applied.
     * @throws DiagnosticThresholdException
     */
    public function collect(string $filePath, array $context = []): array
    {
        $all = [];
        foreach ($this->sources as $source) {
            array_push($all, ...$source->collect($filePath, $context));
        }

        // Apply policy overrides
        $result = [];
        foreach ($all as $diagnostic) {
            $override = $this->policy[$diagnostic->rule] ?? null;
            if ($override !== null) {
                $diagnostic = $diagnostic->withSeverity($override);
            }
            if (! $diagnostic->isIgnored()) {
                $result[] = $diagnostic;
            }
        }

        // Apply threshold
        if ($this->threshold !== null) {
            $severityOrder = [
                DiagnosticSeverity::Info->value    => 1,
                DiagnosticSeverity::Warning->value => 2,
                DiagnosticSeverity::Error->value   => 3,
            ];
            $thresholdLevel = $severityOrder[$this->threshold->value] ?? 0;
            $exceeding = array_filter(
                $result,
                fn(Diagnostic $d) => ($severityOrder[$d->severity->value] ?? 0) >= $thresholdLevel
            );
            if (! empty($exceeding)) {
                throw new DiagnosticThresholdException(array_values($exceeding), $this->threshold);
            }
        }

        return $result;
    }

    /**
     * Collect across a list of files, merging all diagnostics.
     * Threshold is applied once across the full merged collection.
     *
     * @param  string[]             $filePaths
     * @param  array<string, mixed> $context
     * @return Diagnostic[]
     * @throws DiagnosticThresholdException
     */
    public function collectFiles(array $filePaths, array $context = []): array
    {
        // Temporarily disable per-file threshold; apply once at the end
        $savedThreshold  = $this->threshold;
        $this->threshold = null;

        $all = [];
        foreach ($filePaths as $path) {
            array_push($all, ...$this->collect($path, $context));
        }

        $this->threshold = $savedThreshold;

        // Apply threshold over full merged collection
        if ($this->threshold !== null) {
            $severityOrder = [
                DiagnosticSeverity::Info->value    => 1,
                DiagnosticSeverity::Warning->value => 2,
                DiagnosticSeverity::Error->value   => 3,
            ];
            $thresholdLevel = $severityOrder[$this->threshold->value] ?? 0;
            $exceeding = array_filter(
                $all,
                fn(Diagnostic $d) => ($severityOrder[$d->severity->value] ?? 0) >= $thresholdLevel
            );
            if (! empty($exceeding)) {
                throw new DiagnosticThresholdException(array_values($exceeding), $this->threshold);
            }
        }

        return $all;
    }

    public function getSources(): array
    {
        return $this->sources;
    }
}
