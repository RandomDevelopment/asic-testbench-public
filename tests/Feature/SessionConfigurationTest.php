<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Tests\TestCase;

class SessionConfigurationTest extends TestCase
{
    public function test_cookie_default_follows_the_configured_public_url(): void
    {
        $environment = Env::getRepository();
        $url = $environment->get('APP_URL');
        $secure = $environment->get('SESSION_SECURE_COOKIE');
        try {
            $environment->set('SESSION_SECURE_COOKIE', 'null');
            foreach (['http://bench.example.invalid' => false, 'https://bench.example.invalid' => true, 'HTTPS://bench.example.invalid' => true] as $publicUrl => $expected) {
                $environment->set('APP_URL', $publicUrl);
                $settings = require config_path('session.php');
                $this->assertSame($expected, $settings['secure']);
            }
            $environment->set('SESSION_SECURE_COOKIE', 'true');
            $environment->set('APP_URL', 'http://bench.example.invalid');
            $settings = require config_path('session.php');
            $this->assertTrue($settings['secure']);
            $environment->set('SESSION_SECURE_COOKIE', 'false');
            $environment->set('APP_URL', 'https://bench.example.invalid');
            $settings = require config_path('session.php');
            $this->assertFalse($settings['secure']);
        } finally {
            $url === null ? $environment->clear('APP_URL') : $environment->set('APP_URL', $url);
            $secure === null ? $environment->clear('SESSION_SECURE_COOKIE') : $environment->set('SESSION_SECURE_COOKIE', $secure);
        }
    }
}
