<?php

namespace App\Infrastructure;

final class SourcePolicy
{
    /** @return list<string> */
    public static function violations(string $path, string $source): array
    {
        $errors = [];
        if (str_starts_with($path, 'app/Domain/') && (self::hasFrameworkHelperCall($source) || self::hasDependency($source, '/^(?:Illuminate(?:\\\\|$)|App\\\\(?:Infrastructure|Jobs|Livewire|Http)(?:\\\\|$))/i'))) {
            $errors[] = 'domain-boundary';
        }
        if (self::hasEmbeddedSecret($source)) {
            $errors[] = 'embedded-secret';
        }
        if (self::hasProcessExecution($source) || self::hasDependency($source, '/^(?:Symfony\\\\Component\\\\Process(?:\\\\|$)|Illuminate\\\\Process(?:\\\\|$)|Illuminate\\\\Support\\\\Facades\\\\Process$)/i')) {
            $errors[] = 'process-execution';
        }

        return $errors;
    }

    private static function hasFrameworkHelperCall(string $source): bool
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $aliases = [];
        foreach ($tokens as $index => $token) {
            if (! is_array($token) || $token[0] !== T_USE || ($tokens[$index + 1][0] ?? null) !== T_FUNCTION) {
                continue;
            }
            $parts = [];
            for ($next = $index + 2; $next < count($tokens) && $tokens[$next] !== ';'; $next++) {
                $parts[] = is_array($tokens[$next]) ? $tokens[$next][1] : $tokens[$next];
            }
            foreach (explode(',', implode(' ', $parts)) as $entry) {
                $import = preg_split('/\s+as\s+/i', trim($entry));
                $name = ltrim($import[0], '\\');
                $segments = explode('\\', $name);
                $aliases[strtolower($import[1] ?? end($segments))] = $name;
            }
        }
        foreach ($tokens as $index => $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            $previousText = is_array($previous) ? strtolower($previous[1]) : $previous;
            $name = $token[0] === T_NAME_FULLY_QUALIFIED ? ltrim($token[1], '\\') : ($aliases[strtolower($token[1])] ?? $token[1]);
            if (in_array($previousText, ['->', '?->', '::', 'function', 'new'], true) || ! function_exists($name)) {
                continue;
            }
            $file = (new \ReflectionFunction($name))->getFileName();
            if (is_string($file) && str_contains($file, '/vendor/laravel/framework/')) {
                return true;
            }
        }

        return false;
    }

    private static function hasEmbeddedSecret(string $source): bool
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_VARIABLE
                && preg_match('/^\$(?:password|secret|token|apiKey)$/i', $token[1])
                && ($tokens[$index + 1] ?? null) === '='
                && ($tokens[$index + 2][0] ?? null) === T_CONSTANT_ENCAPSED_STRING
                && strlen($tokens[$index + 2][1]) > 2) {
                return true;
            }
        }

        return false;
    }

    private static function hasProcessExecution(string $source): bool
    {
        $forbidden = ['shell_exec', 'exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec'];
        $tokens = array_values(array_filter(token_get_all($source), static fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $functionImport = false;
        $callables = [];
        foreach ($tokens as $index => $token) {
            if ($token === ';') {
                $functionImport = false;
            }
            if (is_array($token) && $token[0] === T_USE && ($tokens[$index + 1][0] ?? null) === T_FUNCTION) {
                $functionImport = true;
            }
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
                if ($functionImport) {
                    return true;
                }
            }
            if ($token[0] === T_VARIABLE) {
                if ($next === '=') {
                    $value = $tokens[$index + 2] ?? null;
                    // ponytail: retain possible literal targets across reassignment. Use an AST analyzer if this rejects legitimate callable reuse.
                    $callables[$token[1]] = ($callables[$token[1]] ?? false) || is_array($value) && $value[0] === T_CONSTANT_ENCAPSED_STRING
                        && in_array(strtolower(ltrim(substr($value[1], 1, -1), '\\')), $forbidden, true);
                }
                if ($next === '(' && ($callables[$token[1]] ?? false) && ! in_array($previousText, ['->', '?->', '::'], true)) {
                    return true;
                }
            }
            if ($token[0] !== T_CONSTANT_ENCAPSED_STRING || ! in_array(strtolower(ltrim(substr($token[1], 1, -1), '\\')), $forbidden, true)) {
                continue;
            }
            if ($next === '(' || ($next === ')' && ($tokens[$index + 2] ?? null) === '(')) {
                return true;
            }
            // ponytail: literal callable targets only. Use an AST analyzer if computed callables are introduced.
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

    private static function hasDependency(string $source, string $pattern): bool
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
                $names[] = [$token[1], $token[0] === T_NAME_FULLY_QUALIFIED];
            }
            if ($token[0] !== T_USE) {
                continue;
            }
            $next = $index + 1;
            while ($next < count($tokens) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $next++;
            }
            if (($tokens[$next] ?? null) === '(') {
                continue;
            }
            $import = '';
            while (++$index < count($tokens) && $tokens[$index] !== ';' && $tokens[$index] !== '}') {
                $part = $tokens[$index];
                if (is_array($part) && in_array($part[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $import .= is_array($part) ? $part[1] : $part;
            }
            $import = trim(preg_replace('/^(?:function|const)\s+/', '', trim($import)));
            $prefix = '';
            if (str_contains($import, '{')) {
                [$before, $inside] = explode('{', $import, 2);
                if (str_ends_with(trim($before), '\\')) {
                    $prefix = $before;
                    $import = rtrim($inside, '} ');
                } else {
                    $import = $before;
                }
            }
            foreach (explode(',', $import) as $entry) {
                $parts = preg_split('/\s+as\s+/i', trim($entry));
                $name = ltrim($prefix.$parts[0], '\\');
                $segments = explode('\\', $name);
                $aliases[strtolower($parts[1] ?? end($segments))] = $name;
                $names[] = [$name, true];
            }
        }
        foreach ($names as [$name, $absolute]) {
            $name = ltrim($name, '\\');
            $parts = explode('\\', $name, 2);
            $resolved = $absolute ? $name : ($aliases[strtolower($parts[0])] ?? $parts[0]).(isset($parts[1]) ? '\\'.$parts[1] : '');
            if (preg_match($pattern, $resolved)) {
                return true;
            }
        }

        return false;
    }
}
