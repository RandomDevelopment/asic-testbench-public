<?php

namespace App\Infrastructure;

final class SourcePolicy
{
    /** @return list<string> */
    public static function violations(string $path, string $source): array
    {
        $errors = [];
        if (str_starts_with($path, 'app/Domain/') && (self::hasFrameworkHelperCall($source) || self::hasDependency($source, '/^(?:(?:Illuminate|Symfony|Livewire|Twig)(?:\\\\|$)|App\\\\(?!Domain(?:\\\\|$)))/i'))) {
            $errors[] = 'domain-boundary';
        }
        if (self::hasEmbeddedSecret($source)) {
            $errors[] = 'embedded-secret';
        }
        if (self::hasProcessExecution($source) || self::hasDependency($source, '/^(?:Symfony\\\\Component\\\\Process(?:\\\\|$)|Illuminate\\\\Process(?:\\\\|$)|Illuminate\\\\Support\\\\Facades\\\\Process$|Process$)/i')) {
            $errors[] = 'process-execution';
        }

        return $errors;
    }

    private static function hasFrameworkHelperCall(string $source): bool
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $aliases = self::functionAliases($source);
        foreach ($tokens as $index => $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true) || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $previous = $tokens[$index - 1] ?? null;
            $previousText = is_array($previous) ? strtolower($previous[1]) : $previous;
            $name = $token[0] === T_NAME_RELATIVE ? substr($token[1], 10) : ($token[0] === T_NAME_FULLY_QUALIFIED ? ltrim($token[1], '\\') : ($aliases[strtolower($token[1])] ?? $token[1]));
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

    /** @return array<string, string> */
    private static function functionAliases(string $source): array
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

        return $aliases;
    }

    private static function hasEmbeddedSecret(string $source): bool
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $index => $token) {
            if (! is_array($token) || $token[0] !== T_VARIABLE
                || ! preg_match('/^\$(?:password|secret|token|apiKey)$/i', $token[1])
                || ($tokens[$index + 1] ?? null) !== '=') {
                continue;
            }
            $value = $tokens[$index + 2] ?? null;
            if (is_array($value) && $value[0] === T_CONSTANT_ENCAPSED_STRING && strlen($value[1]) > 2) {
                return true;
            }
            if (is_array($value) && $value[0] === T_START_HEREDOC
                && ($tokens[$index + 3][0] ?? null) === T_ENCAPSED_AND_WHITESPACE
                && strlen($tokens[$index + 3][1]) > 0
                && ($tokens[$index + 4][0] ?? null) === T_END_HEREDOC) {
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
        $calls = [];
        $functionAliases = self::functionAliases($source);
        $callbackArguments = ['call_user_func' => 0, 'call_user_func_array' => 0, 'array_map' => 0, 'array_filter' => 1, 'array_walk' => 1, 'array_walk_recursive' => 1, 'array_reduce' => 1, 'usort' => 1, 'uasort' => 1, 'uksort' => 1, 'preg_replace_callback' => 1, 'register_shutdown_function' => 0, 'register_tick_function' => 0, 'set_error_handler' => 0, 'set_exception_handler' => 0, 'ob_start' => 0];
        foreach ($tokens as $index => $token) {
            if (in_array($token, ['(', '[', '{'], true)) {
                $caller = $tokens[$index - 1] ?? null;
                $before = $tokens[$index - 2] ?? null;
                $beforeText = is_array($before) ? strtolower($before[1]) : $before;
                $name = $token === '(' && is_array($caller) && in_array($caller[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)
                    && ! in_array($beforeText, ['->', '?->', '::', 'function', 'new'], true) ? strtolower($caller[0] === T_NAME_FULLY_QUALIFIED ? ltrim($caller[1], '\\') : ($caller[0] === T_NAME_RELATIVE ? substr($caller[1], 10) : ($functionAliases[strtolower($caller[1])] ?? $caller[1]))) : null;
                $calls[] = ['name' => $name, 'argument' => 0, 'parameter' => null];
            } elseif (in_array($token, [')', ']', '}'], true)) {
                array_pop($calls);
            } elseif ($token === ',' && $calls !== []) {
                $calls[array_key_last($calls)]['argument']++;
                $calls[array_key_last($calls)]['parameter'] = null;
            }
            if ($token === ':' && $calls !== [] && is_array($tokens[$index - 1] ?? null) && $tokens[$index - 1][0] === T_STRING) {
                $calls[array_key_last($calls)]['parameter'] = $tokens[$index - 1][1];
            }
            if ($token === ';') {
                $functionImport = false;
            }
            if (is_array($token) && $token[0] === T_USE && ($tokens[$index + 1][0] ?? null) === T_FUNCTION) {
                $functionImport = true;
            }
            if (is_array($token) && $token[0] === T_EVAL) {
                return true;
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
            if (in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)
                && in_array(strtolower(ltrim($token[0] === T_NAME_RELATIVE ? substr($token[1], 10) : $token[1], '\\')), $forbidden, true)) {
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
                    // ponytail: track sequential assignments conservatively. Use an AST analyzer for control-flow-sensitive callable reuse.
                    $callables[$token[1]] = ($callables[$token[1]] ?? false) || (is_array($value) && $value[0] === T_CONSTANT_ENCAPSED_STRING
                        && in_array(strtolower(ltrim(substr($value[1], 1, -1), '\\')), $forbidden, true))
                        || (is_array($value) && $value[0] === T_VARIABLE && ($callables[$value[1]] ?? false));
                }
                if ($next === '(' && ($callables[$token[1]] ?? false) && ! in_array($previousText, ['->', '?->', '::'], true)) {
                    return true;
                }
            }
            if (! (($token[0] === T_CONSTANT_ENCAPSED_STRING && in_array(strtolower(ltrim(substr($token[1], 1, -1), '\\')), $forbidden, true))
                || ($token[0] === T_VARIABLE && ($callables[$token[1]] ?? false)))) {
                continue;
            }
            if ($next === '(' || ($next === ')' && ($tokens[$index + 2] ?? null) === '(')) {
                return true;
            }
            // ponytail: known callback targets in these invoking APIs only. Extend the map when another API is used.
            $call = end($calls);
            if ($call !== false && $call['name'] !== null && isset($callbackArguments[$call['name']])
                && ($call['parameter'] === null ? $callbackArguments[$call['name']] === $call['argument']
                    : (new \ReflectionFunction($call['name']))->getParameters()[$callbackArguments[$call['name']]]->getName() === $call['parameter'])) {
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
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literal = substr($token[1], 1, -1);
                if (str_contains($literal, '\\')) {
                    $names[] = [$token[1][0] === '"' ? stripcslashes($literal) : str_replace('\\\\', '\\', $literal), true];
                }
            }
            if ($token[0] === T_STRING) {
                $next = $index + 1;
                while ($next < count($tokens) && is_array($tokens[$next]) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $next++;
                }
                if (($tokens[$next][0] ?? null) === T_DOUBLE_COLON) {
                    $names[] = [$token[1], false];
                }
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
