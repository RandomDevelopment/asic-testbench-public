<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class TrustedProxyConfigurationTest extends TestCase
{
    #[DataProvider('proxyConfigurations')]
    public function test_proxy_configuration_requires_explicit_addresses(string $value, ?array $expected): void
    {
        $script = 'require "vendor/autoload.php"; $config = is_file("config/trustedproxy.php") ? require "config/trustedproxy.php" : ["proxies" => []]; echo json_encode($config["proxies"]);';
        $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 2), ['TRUSTED_PROXIES' => $value]);
        $status = $process->run();
        if ($expected === null) {
            $this->assertNotSame(0, $status);
        } else {
            $this->assertSame(0, $status, $process->getErrorOutput());
            $this->assertSame($expected, json_decode($process->getOutput(), true));
        }
    }

    public static function proxyConfigurations(): array
    {
        return [
            ['', []],
            [' 192.0.2.10, 2001:db8::10 ', ['192.0.2.10', '2001:db8::10']],
            ['192.0.2.0/24,2001:db8::/64', ['192.0.2.0/24', '2001:db8::/64']],
            ['*', null], ['REMOTE_ADDR', null], ['0.0.0.0/0', null], ['::/0', null],
            ['invalid.host', null], ['192.0.2.1/33', null], ['2001:db8::/129', null],
        ];
    }
}
