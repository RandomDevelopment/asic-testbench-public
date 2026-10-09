<?php

namespace App\Infrastructure;

final class SourcePolicy
{
    /** @return list<string> */
    public static function violations(string $path, string $source): array
    {
        $errors = [];
        if (str_starts_with($path, 'app/Domain/') && self::hasDomainDependency($source)) {
            $errors[] = 'domain-boundary';
        }
        if (preg_match('/\$(?:password|secret|token|apiKey)\s*=\s*[\'\"][^\'\"]+[\'\"]/i', $source)) {
            $errors[] = 'embedded-secret';
        }
        if (in_array('`', token_get_all($source), true)
            || preg_match('/\b(?:call_user_func|call_user_func_array)\s*\(\s*[\'"]\\\\?(?:shell_exec|exec|system|passthru|proc_open|popen)[\'"]/i', $source)
            || preg_match('/\$[a-zA-Z_][a-zA-Z0-9_]*\s*=\s*[\'"]\\\\?(?:shell_exec|exec|system|passthru|proc_open|popen)[\'"]/i', $source)
            || preg_match('/\b(?:shell_exec|exec|system|passthru|proc_open|popen)\s*\(/i', $source)
            || preg_match('/\buse\s+function\s+\\\\?(?:shell_exec|exec|system|passthru|proc_open|popen)\b/i', $source)) {
            $errors[] = 'process-execution';
        }

        return $errors;
    }

    private static function hasDomainDependency(string $source): bool
    {
        $tokens = token_get_all($source);
        $aliases = [];
        $names = [];
        for ($index = 0; $index < count($tokens); $index++) {
            $token = $tokens[$index];
            if (! is_array($token)) {
                continue;
            }
            if (in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $names[] = ltrim($token[1], '\\');
            }
            if ($token[0] !== T_USE) {
                continue;
            }
            $next = $index + 1;
            while ($next < count($tokens) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
                $next++;
            }
            if (($tokens[$next] ?? null) === '(') {
                continue;
            }
            $import = '';
            while (++$index < count($tokens) && $tokens[$index] !== ';') {
                $part = $tokens[$index];
                if (is_array($part) && in_array($part[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $import .= is_array($part) ? $part[1] : $part;
            }
            $import = trim(preg_replace('/^(?:function|const)\s+/', '', trim($import)));
            $prefix = '';
            if (str_contains($import, '{')) {
                [$prefix, $import] = explode('{', $import, 2);
                $import = rtrim($import, '} ');
            }
            foreach (explode(',', $import) as $entry) {
                $parts = preg_split('/\s+as\s+/i', trim($entry));
                $name = ltrim($prefix.$parts[0], '\\');
                $segments = explode('\\', $name);
                $aliases[strtolower($parts[1] ?? end($segments))] = $name;
                $names[] = $name;
            }
        }
        foreach ($names as $name) {
            $parts = explode('\\', $name, 2);
            $resolved = ($aliases[strtolower($parts[0])] ?? $parts[0]).(isset($parts[1]) ? '\\'.$parts[1] : '');
            if (preg_match('/^(?:Illuminate(?:\\\\|$)|App\\\\(?:Infrastructure|Jobs|Livewire|Http)(?:\\\\|$))/i', $resolved)) {
                return true;
            }
        }

        return false;
    }
}
