<?php

namespace App\Infrastructure;

final class SourcePolicy
{
    /** @return list<string> */
    public static function violations(string $path, string $source): array
    {
        $errors = [];
        if (str_starts_with($path, 'app/Domain/') && preg_match('/(?:Illuminate|App\\\\Infrastructure|App\\\\Jobs|App\\\\Livewire)\\\\/', $source)) {
            $errors[] = 'domain-boundary';
        }
        if (preg_match('/\$(?:password|secret|token|apiKey)\s*=\s*[\'\"][^\'\"]+[\'\"]/i', $source)) {
            $errors[] = 'embedded-secret';
        }
        if (preg_match('/\b(?:shell_exec|exec|system|passthru|proc_open|popen)\s*\(/i', $source)
            || preg_match('/\buse\s+function\s+\\\\?(?:shell_exec|exec|system|passthru|proc_open|popen)\b/i', $source)) {
            $errors[] = 'process-execution';
        }

        return $errors;
    }
}
