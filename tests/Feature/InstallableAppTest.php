<?php

namespace Tests\Feature;

use Tests\TestCase;

class InstallableAppTest extends TestCase
{
    public function test_manifest_and_service_worker_are_served(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('ZUKO Meet', $manifest['name']);
        foreach ($manifest['icons'] as $icon) {
            $this->assertFileExists(public_path(ltrim($icon['src'], '/')));
        }
        $this->assertStringContainsString('/hors-ligne', file_get_contents(public_path('sw.js')));
    }

    public function test_offline_page(): void
    {
        $this->get('/hors-ligne')->assertOk()->assertSee('Pas de connexion');
    }

    public function test_pages_link_the_manifest(): void
    {
        $this->get('/hors-ligne')->assertSee('manifest.webmanifest');
    }
}
