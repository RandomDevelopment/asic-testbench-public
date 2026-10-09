<?php

namespace Tests\Unit;

use App\Infrastructure\SourcePolicy;
use PHPUnit\Framework\TestCase;

class QualityPolicyTest extends TestCase
{
    public function test_domain_cannot_depend_on_framework_or_adapters(): void
    {
        $this->assertSame(['domain-boundary'], SourcePolicy::violations('app/Domain/Probe.php', '<?php use Illuminate\\Support\\Facades\\DB;'));
        $this->assertSame([], SourcePolicy::violations('app/Domain/Probe.php', '<?php namespace App\\Domain;'));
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
