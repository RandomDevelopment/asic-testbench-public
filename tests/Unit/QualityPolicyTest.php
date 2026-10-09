<?php

namespace Tests\Unit;

use App\Infrastructure\SourcePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class QualityPolicyTest extends TestCase
{
    public function test_domain_cannot_depend_on_framework_or_adapters(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php use Illuminate\\Support\\Facades\\DB;'));
        $this->assertSame([], SourcePolicy::violations('app/Domain/Probe.php', '<?php namespace App\\Domain;'));
    }

    public function test_grouped_and_root_alias_imports_cannot_bypass_domain_boundary(): void
    {
        foreach (['<?php use App\\{Infrastructure\\Probe};', '<?php use Illuminate as Framework; new Framework\\Support\\Collection;', '<?php use App as Root; new Root\\Infrastructure\\Probe;', '<?php $callback = function () use ($value) { return new \\Illuminate\\Support\\Collection; };'] as $source) {
            $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', $source));
        }
        $this->assertSame([], SourcePolicy::violations('app/Domain/Probe.php', '<?php use App\\{Domain\\Value};'));
    }

    public function test_policy_rejects_both_forms_of_development_dependency_version(): void
    {
        $root = sys_get_temp_dir().'/policy-'.bin2hex(random_bytes(6));
        mkdir($root.'/scripts/testing', 0777, true);
        foreach (['app', 'routes', 'bootstrap', 'config', 'public'] as $directory) {
            mkdir($root.'/'.$directory);
        }
        mkdir($root.'/database/migrations', 0777, true);
        mkdir($root.'/resources/views', 0777, true);
        file_put_contents($root.'/artisan', '<?php');
        symlink(dirname(__DIR__, 2).'/vendor', $root.'/vendor');
        copy(dirname(__DIR__, 2).'/scripts/testing/policy.php', $root.'/scripts/testing/policy.php');
        try {
            foreach (['dev-main' => 1, 'v1.x-dev' => 1, 'v1.0.0' => 0] as $version => $expected) {
                file_put_contents($root.'/composer.lock', json_encode(['packages' => [['name' => 'synthetic/package', 'version' => $version, 'dist' => ['reference' => 'synthetic-locked-reference']]], 'packages-dev' => []]));
                $process = new Process([PHP_BINARY, $root.'/scripts/testing/policy.php']);
                $this->assertSame($expected, $process->run(), $process->getErrorOutput().$process->getOutput());
                $this->assertSame($expected === 0, json_decode($process->getOutput(), true)['passed']);
            }
            file_put_contents($root.'/public/probe.php', '<?php $value = ;');
            $process = new Process([PHP_BINARY, $root.'/scripts/testing/policy.php']);
            $this->assertSame(1, $process->run(), $process->getOutput());
            unlink($root.'/public/probe.php');
            file_put_contents($root.'/artisan', '<?php $value = ;');
            $process = new Process([PHP_BINARY, $root.'/scripts/testing/policy.php']);
            $this->assertSame(1, $process->run(), $process->getOutput());
            file_put_contents($root.'/artisan', '<?php');
            mkdir($root.'/database/seeders');
            mkdir($root.'/database/factories');
            foreach (['routes', 'bootstrap', 'config', 'public', 'database/seeders', 'database/factories'] as $directory) {
                file_put_contents($root.'/'.$directory.'/probe.php', '<?php shell_exec("synthetic-command");');
                $process = new Process([PHP_BINARY, $root.'/scripts/testing/policy.php']);
                $this->assertSame(1, $process->run());
                $this->assertSame($directory.'/probe.php', json_decode($process->getOutput(), true)['violations'][0]['path']);
                unlink($root.'/'.$directory.'/probe.php');
            }
            foreach (['{{ shell_exec("id") }}' => 1, '@php system("id"); @endphp' => 1, '<x-probe :title="shell_exec(\'id\')" />' => 1, '{{-- {{ shell_exec("id") }} --}}' => 0, '@verbatim {{ shell_exec("id") }} @endverbatim' => 0, '@php $value = ; @endphp' => 1] as $source => $expected) {
                file_put_contents($root.'/resources/views/probe.blade.php', $source);
                $process = new Process([PHP_BINARY, $root.'/scripts/testing/policy.php']);
                $this->assertSame($expected, $process->run(), $process->getErrorOutput().$process->getOutput());
            }
        } finally {
            foreach (['routes', 'bootstrap', 'config', 'public', 'database/seeders', 'database/factories'] as $directory) {
                if (is_file($root.'/'.$directory.'/probe.php')) {
                    unlink($root.'/'.$directory.'/probe.php');
                }
            }
            unlink($root.'/resources/views/probe.blade.php');
            rmdir($root.'/resources/views');
            rmdir($root.'/resources');
            unlink($root.'/artisan');
            unlink($root.'/composer.lock');
            unlink($root.'/scripts/testing/policy.php');
            unlink($root.'/vendor');
            foreach (['database/seeders', 'database/factories', 'database/migrations', 'database', 'app', 'routes', 'bootstrap', 'config', 'public', 'scripts/testing', 'scripts', ''] as $directory) {
                rmdir($root.'/'.$directory);
            }
        }
    }

    public function test_http_dependencies_and_literal_process_callables_are_rejected(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php use App\\Http\\Controllers\\Controller;'));
        foreach (['<?php call_user_func("exec", "synthetic-command");', '<?php $run = "system"; $run("synthetic-command");'] as $source) {
            $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
        }
    }

    public function test_process_policy_rejects_pcntl_and_ignores_non_calls(): void
    {
        foreach (['<?php pcntl_exec("/bin/sh", []);', '<?php use function \pcntl_exec as replaceProcess;'] as $source) {
            $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
        }
        foreach (['<?php $agent->exec($request);', '<?php Agent::exec($request);', '<?php $agent?->exec($request);', '<?php $text = "exec() shell_exec()";', '<?php // shell_exec("id");', '<?php function exec($request) {}'] as $source) {
            $this->assertSame([], SourcePolicy::violations('app/Probe.php', $source));
        }
    }

    public function test_commented_captures_and_multi_function_imports_are_checked(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php function () use /* comment */ ($value) { return new \\Illuminate\\Support\\Collection; };'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php use function strlen as length, exec as run; run("id");'));
    }

    public function test_policy_distinguishes_callable_invocation_and_credential_assignments_from_prose(): void
    {
        foreach (['<?php $label = "system";', '<?php // $password = "example";', '<?php $help = \'$password = "example"\';'] as $source) {
            $this->assertSame([], SourcePolicy::violations('app/Probe.php', $source));
        }
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php $run = "system"; $run("test");'));
        $this->assertSame(['embedded-secret'], SourcePolicy::violations('app/Probe.php', '<?php $password /* comment */ = "synthetic";'));
    }

    public function test_conditional_reassignment_cannot_clear_a_forbidden_callable(): void
    {
        foreach (['<?php $run = "system"; if (false) { $run = "strlen"; } $run("id");', '<?php $run = "system"; $run = "strlen"; $run("test");'] as $source) {
            $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
        }
    }

    public function test_installed_process_apis_and_direct_literal_calls_are_rejected(): void
    {
        foreach (['<?php use Symfony\\Component\\Process\\Process; (new Process(["id"]))->run();', '<?php use Illuminate\\Support\\Facades\\Process; Process::run("id");', '<?php \'system\'("id");', '<?php (\'system\')("id");'] as $source) {
            $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
        }
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php class Probe { use SafeTrait, \\Illuminate\\Notifications\\Notifiable { SafeTrait::foo insteadof \\Illuminate\\Notifications\\Notifiable; } }'));
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php class Probe { use SafeTrait {} public function value() { return new \\Illuminate\\Support\\Collection; } }'));
    }

    public function test_domain_rejects_loaded_framework_helpers_and_allows_plain_php_calls(): void
    {
        foreach (['collect([])', 'app()', 'config("app.name")', '\\collect([])'] as $call) {
            $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php '.$call.';'));
        }
        $this->assertSame([], SourcePolicy::violations('app/Domain/Probe.php', '<?php strlen("safe"); $object->config();'));
    }

    public function test_domain_rejects_application_dependencies_outside_domain(): void
    {
        foreach (['Providers\\AppServiceProvider', 'Models\\User', 'Application\\Service', 'Console\\Command'] as $dependency) {
            $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php use App\\'.$dependency.';'));
        }
        $this->assertSame([], SourcePolicy::violations('app/Domain/Probe.php', '<?php use App\\Domain\\Value; use App as Root; new Root\\Domain\\Value;'));
    }

    public function test_nowdoc_and_literal_heredoc_secrets_are_rejected(): void
    {
        foreach (["<?php \$password = <<<'PASS'\nsynthetic-secret\nPASS;", "<?php \$token = <<<PASS\nsynthetic-secret\nPASS;"] as $source) {
            $this->assertSame(['embedded-secret'], SourcePolicy::violations('app/Probe.php', $source));
        }
        $this->assertSame([], SourcePolicy::violations('app/Probe.php', "<?php \$password = <<<PASS\n{\$configured}\nPASS;"));
    }

    public function test_domain_cannot_alias_a_global_framework_helper(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php use function collect as makeCollection; makeCollection([]);'));
        $this->assertSame([], SourcePolicy::violations('app/Domain/Probe.php', '<?php use function strlen as collect; collect("safe");'));
    }

    public function test_fully_qualified_dependencies_ignore_local_aliases(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php use App\\Domain\\Value as Illuminate; new \\Illuminate\\Support\\Collection;'));
    }

    public function test_invoking_callback_apis_cannot_execute_process_literals(): void
    {
        foreach (['<?php array_map("system", ["id"]);', '<?php array_filter(["id"], "exec");', '<?php array_walk(["id"], "system");', '<?php usort(["id"], "system");', '<?php preg_replace_callback("/./", "system", "id");'] as $source) {
            $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
        }
        $this->assertSame([], SourcePolicy::violations('app/Probe.php', '<?php $object->array_map("system", []);'));
    }

    #[DataProvider('unsafeProcessSources')]
    public function test_known_process_escapes_are_rejected(string $source): void
    {
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
    }

    public static function unsafeProcessSources(): array
    {
        return [
            ["<?php eval('system(\"id\");');"],
            ['<?php array_filter(callback: "system", array: ["id"]);'],
            ['<?php use function array_map as map; map("system", ["id"]);'],
            ['<?php \\Process::run("id");'],
        ];
    }

    public function test_domain_rejects_framework_class_literals(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php $class = "Illuminate\\\\Support\\\\Collection"; new $class;'));
    }

    public function test_concrete_laravel_process_classes_are_forbidden(): void
    {
        foreach (['<?php (new \\Illuminate\\Process\\Factory)->newPendingProcess()->run("id");', '<?php use Illuminate\\Process\\PendingProcess;'] as $source) {
            $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
        }
    }

    #[DataProvider('forwardedProcessSources')]
    public function test_forwarded_process_callables_are_rejected(string $source): void
    {
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
    }

    public static function forwardedProcessSources(): array
    {
        return [
            ['<?php $run = "system"; $forward = $run; $forward("id");'],
            ['<?php $run = "system"; $forward = $run; $again = $forward; $again("id");'],
            ['<?php $run = "system"; $forward = $run; array_map($forward, ["id"]);'],
        ];
    }

    public function test_namespace_relative_process_calls_are_rejected(): void
    {
        $this->assertSame(['process-execution'], SourcePolicy::violations('routes/probe.php', '<?php namespace\system("id");'));
        $this->assertSame([], SourcePolicy::violations('routes/probe.php', '<?php namespace\strlen("safe");'));
    }

    public function test_domain_rejects_symfony_web_dependencies(): void
    {
        foreach (['<?php use Symfony\Component\HttpFoundation\Request;', '<?php use Symfony\Component as Framework; new Framework\HttpKernel\Kernel;', '<?php use Livewire\Component;', '<?php use Twig\Environment;'] as $source) {
            $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', $source));
        }
        $this->assertSame([], SourcePolicy::violations('app/Http/Probe.php', '<?php use Symfony\Component\HttpFoundation\Request;'));
    }

    #[DataProvider('additionalProcessSources')]
    public function test_additional_process_entry_points_are_rejected(string $source): void
    {
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', $source));
    }

    public static function additionalProcessSources(): array
    {
        return [['<?php Process::run("id");'], ['<?php ob_start("system");']];
    }

    #[DataProvider('unreadablePaths')]
    public function test_unreadable_source_files_fail_policy(string $path): void
    {
        $root = sys_get_temp_dir().'/policy-unreadable-'.bin2hex(random_bytes(6));
        mkdir($root.'/scripts/testing', 0777, true);
        mkdir($root.'/resources/views', 0777, true);
        mkdir($root.'/public');
        symlink(dirname(__DIR__, 2).'/vendor', $root.'/vendor');
        copy(dirname(__DIR__, 2).'/scripts/testing/policy.php', $root.'/scripts/testing/policy.php');
        file_put_contents($root.'/composer.lock', '{"packages":[],"packages-dev":[]}');
        file_put_contents($root.'/artisan', '<?php');
        file_put_contents($root.'/'.$path, '<?php shell_exec("id");');
        chmod($root.'/'.$path, 0000);
        try {
            $process = new Process([PHP_BINARY, $root.'/scripts/testing/policy.php']);
            $this->assertSame(1, $process->run(), $process->getOutput().$process->getErrorOutput());
            $this->assertContains(['path' => $path, 'rule' => 'unreadable-source'], json_decode($process->getOutput(), true)['violations']);
        } finally {
            chmod($root.'/'.$path, 0600);
            if ($path !== 'artisan') {
                unlink($root.'/'.$path);
            }
            foreach (['composer.lock', 'artisan', 'vendor', 'scripts/testing/policy.php'] as $file) {
                unlink($root.'/'.$file);
            }
            foreach (['resources/views', 'resources', 'public', 'scripts/testing', 'scripts', ''] as $directory) {
                rmdir($root.'/'.$directory);
            }
        }
    }

    public static function unreadablePaths(): array
    {
        return [['public/probe.php'], ['resources/views/probe.blade.php'], ['artisan']];
    }

    public function test_source_rejects_embedded_credentials_and_process_execution(): void
    {
        $this->assertSame(['embedded-secret'], SourcePolicy::violations('app/Probe.php', '<?php $password = "synthetic-credential";'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php shell_exec("synthetic-command");'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php use function exec as runCommand; runCommand("synthetic-command");'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php use function \shell_exec as runCommand;'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php EXEC("synthetic-command");'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php $output = `synthetic-command`;'));
        $this->assertSame([], SourcePolicy::violations('app/Probe.php', '<?php $password = env("PASSWORD");'));
    }
}
