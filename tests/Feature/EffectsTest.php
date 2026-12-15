<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EffectsTest extends TestCase
{
    use RefreshDatabase;

    public function test_room_offers_noise_reduction_and_background_blur(): void
    {
        $room = $this->room();

        $this->get('/'.$room->code)->assertOk()
            ->assertSee('Réduire le bruit')
            ->assertSee('data-noise', false)
            ->assertSee("Flouter l'arrière-plan", false)
            ->assertSee('data-blur', false)
            ->assertSee('data-blur-switch', false)
            ->assertSee('data-open-settings', false)
            // Bibliothèque du flou servie par ZUKO Meet, jamais par un CDN.
            ->assertSee('js/zukomeet-effects.js', false)
            ->assertSee('data-base="'.url('vendor/mediapipe').'/"', false)
            ->assertDontSee('cdn.jsdelivr.net', false)
            ->assertDontSee('storage.googleapis.com', false);
    }

    public function test_test_page_offers_noise_reduction(): void
    {
        $this->get('/test')->assertOk()->assertSee('Réduire le bruit')->assertSee('data-noise', false);
    }

    public function test_blur_files_are_hosted_with_their_licence(): void
    {
        $dir = public_path('vendor/mediapipe');
        foreach (['vision_bundle.mjs', 'wasm/vision_wasm_internal.js', 'wasm/vision_wasm_internal.wasm', 'models/selfie_segmenter_landscape.tflite', 'LICENSE', 'README.txt'] as $file) {
            $this->assertFileExists($dir.'/'.$file);
        }
        $this->assertStringContainsString('Apache License', file_get_contents($dir.'/LICENSE'));

        // Aucun envoi vers Google : ni statistiques (versions 1.x), ni fichiers chargés ailleurs.
        $bundle = file_get_contents($dir.'/vision_bundle.mjs');
        $this->assertStringNotContainsString('odml.pa.googleapis.com', $bundle);
        $effects = file_get_contents(public_path('js/zukomeet-effects.js'));
        $this->assertDoesNotMatchRegularExpression('~https?://~', $effects);

        // Empreintes publiées dans le README : les fichiers servis sont bien ceux annoncés.
        $readme = file_get_contents($dir.'/README.txt');
        foreach (['vision_bundle.mjs', 'wasm/vision_wasm_internal.js', 'wasm/vision_wasm_internal.wasm', 'models/selfie_segmenter_landscape.tflite'] as $file) {
            $this->assertStringContainsString(hash_file('sha256', $dir.'/'.$file).'  '.$file, $readme);
        }

        $htaccess = file_get_contents(public_path('.htaccess'));
        $this->assertStringContainsString('AddType application/wasm .wasm', $htaccess);
        $this->assertStringContainsString('AddType text/javascript .mjs', $htaccess);
    }
}
