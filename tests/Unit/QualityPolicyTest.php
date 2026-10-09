<?php

namespace Tests\Unit;

use App\Infrastructure\SourcePolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class QualityPolicyTest extends TestCase
{
    public function test_domain_cannot_depend_on_framework_or_adapters(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php use Illuminate\\Support\\Facades\\DB;'));
        $this->assertSame([], SourcePolicy::violations('app/Domain/Probe.php', '<?php namespace App\\Domain;'));
    }

    public function test_policy_rejects_both_forms_of_development_dependency_version(): void
    {
        $root = sys_get_temp_dir().'/policy-'.bin2hex(random_bytes(6));
        mkdir($root.'/scripts/testing', 0777, true);
        mkdir($root.'/app');
        mkdir($root.'/database/migrations', 0777, true);
        symlink(dirname(__DIR__, 2).'/vendor', $root.'/vendor');
        copy(dirname(__DIR__, 2).'/scripts/testing/policy.php', $root.'/scripts/testing/policy.php');
        try {
            foreach (['dev-main' => 1, 'v1.x-dev' => 1, 'v1.0.0' => 0] as $version => $expected) {
                file_put_contents($root.'/composer.lock', json_encode(['packages' => [['name' => 'synthetic/package', 'version' => $version, 'dist' => ['reference' => 'synthetic-locked-reference']]], 'packages-dev' => []]));
                $process = new Process([PHP_BINARY, $root.'/scripts/testing/policy.php']);
                $this->assertSame($expected, $process->run(), $process->getErrorOutput().$process->getOutput());
                $this->assertSame($expected === 0, json_decode($process->getOutput(), true)['passed']);
            }
        } finally {
            unlink($root.'/composer.lock');
            unlink($root.'/scripts/testing/policy.php');
            unlink($root.'/vendor');
            foreach (['database/migrations', 'database', 'app', 'scripts/testing', 'scripts', ''] as $directory) {
                rmdir($root.'/'.$directory);
            }
        }
    }

    public function test_source_rejects_embedded_credentials_and_process_execution(): void
    {
        $this->assertSame(['embedded-secret'], SourcePolicy::violations('app/Probe.php', '<?php $password = "synthetic-credential";'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php shell_exec("synthetic-command");'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php use function exec as runCommand; runCommand("synthetic-command");'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php use function \shell_exec as runCommand;'));
        $this->assertSame(['process-execution'], SourcePolicy::violations('app/Probe.php', '<?php EXEC("synthetic-command");'));
        $this->assertSame([], SourcePolicy::violations('app/Probe.php', '<?php $password = env("PASSWORD");'));
    }
}
