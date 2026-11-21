<?php

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class SyntaxCommandTest extends TestCase
{
    public function test_lint_checks_every_file_without_executing_source_and_preserves_any_failure(): void
    {
        $root = sys_get_temp_dir().'/syntax-'.bin2hex(random_bytes(6));
        mkdir($root.'/scripts/testing', 0777, true);
        mkdir($root.'/app');
        mkdir($root.'/tests');
        copy(dirname(__DIR__, 2).'/scripts/testing/syntax.php', $root.'/scripts/testing/syntax.php');
        file_put_contents($root.'/app/first.php', '<?php $value = ;');
        file_put_contents($root.'/tests/last file.php', '<?php $other = ;');

        try {
            $process = new Process([PHP_BINARY, $root.'/scripts/testing/syntax.php']);
            $this->assertNotSame(0, $process->run());
            $this->assertStringContainsString('first.php', $process->getOutput());
            $this->assertStringContainsString('last file.php', $process->getOutput());

            file_put_contents($root.'/app/first.php', '<?php throw new RuntimeException("Source must not execute");');
            $this->assertNotSame(0, $process->run());
            $this->assertStringContainsString('No syntax errors detected in '.$root.'/app/first.php', $process->getOutput());

            file_put_contents($root.'/tests/last file.php', '<?php function example(): void {}');
            $this->assertSame(0, $process->run(), $process->getErrorOutput());
            $this->assertStringContainsString('No syntax errors detected in '.$root.'/tests/last file.php', $process->getOutput());
        } finally {
            (new Filesystem)->deleteDirectory($root);
        }
    }
}
