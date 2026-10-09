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
        if (self::hasProcessExecution($source)) {
            $errors[] = 'process-execution';
        }

        return $errors;
    }

    private static function hasProcessExecution(string $source): bool
    {
        $forbidden = ['shell_exec', 'exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec'];
        $tokens = array_values(array_filter(token_get_all($source), static fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $index => $token) {
            if ($token === '`') {
                return true;
            }
            if (! is_array($token)) {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;
            $previousText = is_array($previous) ? strtolower($previous[1]) : $previous;
            if (in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                && in_array(strtolower(ltrim($token[1], '\\')), $forbidden, true)) {
                if ($next === '(' && ! in_array($previousText, ['->', '?->', '::', 'function', 'new'], true)) {
                    return true;
                }
                if ($previousText === 'function' && ($tokens[$index - 2][0] ?? null) === T_USE) {
                    return true;
                }
            }
            if ($token[0] !== T_CONSTANT_ENCAPSED_STRING || ! in_array(strtolower(ltrim(substr($token[1], 1, -1), '\\')), $forbidden, true)) {
                continue;
            }
            // ponytail: literal callable targets only. Use an AST analyzer if computed callables are introduced.
            if ($previous === '=' && ($tokens[$index - 2][0] ?? null) === T_VARIABLE) {
                return true;
            }
            $caller = $tokens[$index - 2] ?? null;
            $beforeCaller = $tokens[$index - 3] ?? null;
            $beforeCallerText = is_array($beforeCaller) ? $beforeCaller[1] : $beforeCaller;
            if ($previous === '(' && is_array($caller) && in_array($caller[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                && in_array(strtolower(ltrim($caller[1], '\\')), ['call_user_func', 'call_user_func_array'], true)
                && ! in_array($beforeCallerText, ['->', '?->', '::'], true)) {
                return true;
            }
        }

        return false;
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
