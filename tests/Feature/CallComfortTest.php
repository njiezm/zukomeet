<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Confort de l'appel : plein écran des tuiles, image dans l'image, arrière-plan, réseau, minuteur, raccourcis, haut-parleur. */
class CallComfortTest extends TestCase
{
    use RefreshDatabase;

    private const BACKGROUNDS = ['bureau', 'salon', 'nature', 'degrade'];

    public function test_room_page_offers_the_call_comfort_features(): void
    {
        $room = $this->room();

        $html = $this->get('/'.$room->code)->assertOk()
            // Tuiles : plein écran à côté de « Mettre en grand », qualité de la connexion.
            ->assertSee('zm-tile-full', false)
            ->assertSee('zm-tile-quality', false)
            // Menu « ⋮ » : arrière-plan, image dans l'image, raccourcis.
            ->assertSee('Arrière-plan (flou ou image)', false)
            ->assertSee('data-pip', false)
            ->assertSee("Image dans l'image", false)
            ->assertSee('data-shortcuts-open', false)
            ->assertSee('Raccourcis clavier')
            // Fenêtres ZUKO (jamais celles du navigateur).
            ->assertSee('data-bg-dialog', false)
            ->assertSee('Importer mon image')
            ->assertSee('data-shortcuts', false)
            ->assertSee('Couper ou activer le micro')
            ->assertSee('Lever ou baisser la main')
            // Haut-parleur : avant d'entrer et dans les réglages.
            ->assertSee('data-speaker-test', false)
            ->assertSee('Tester le son')
            ->assertSee('id="zm-speaker"', false)
            ->assertSee('id="zm-speaker-call"', false)
            ->assertSee('css/zukomeet-appel.css', false)
            ->getContent();

        foreach (self::BACKGROUNDS as $name) {
            $this->assertStringContainsString('data-bg="img:'.$name.'"', $html);
            $this->assertStringContainsString(asset('img/fonds/'.$name.'.svg'), $html);
        }
        // Le bouton « Arrière-plan » est aussi dans l'aperçu avant d'entrer.
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'data-bg-open'));

        // zukomeet.js appelle les accroches : les deux fichiers sont chargés avant lui.
        $main = strpos($html, 'js/zukomeet.js');
        $this->assertNotFalse($main);
        $this->assertLessThan($main, strpos($html, 'js/zukomeet-appel.js'));
        $this->assertLessThan($main, strpos($html, 'js/zukomeet-materiel.js'));
    }

    public function test_background_images_are_light_and_self_contained(): void
    {
        foreach (self::BACKGROUNDS as $name) {
            $path = public_path('img/fonds/'.$name.'.svg');
            $this->assertFileExists($path);
            $this->assertLessThan(150 * 1024, filesize($path), $name);

            $svg = file_get_contents($path);
            $doc = new \DOMDocument;
            $this->assertTrue($doc->loadXML($svg), $name.' : SVG valide');
            // Taille fixe (Firefox ne dessine pas sur un canevas un SVG sans largeur ni hauteur).
            $this->assertSame('1280', $doc->documentElement->getAttribute('width'));
            $this->assertSame('720', $doc->documentElement->getAttribute('height'));
            // Rien d'extérieur, rien d'exécutable.
            $this->assertStringNotContainsStringIgnoringCase('<script', $svg);
            $this->assertDoesNotMatchRegularExpression('~(href|url)\s*[=(]\s*["\']?\s*(https?:|//|data:)~i', $svg);
        }
    }

    public function test_call_scripts_send_nothing_to_the_server(): void
    {
        // Images d'arrière-plan importées, sons de test, statistiques réseau : tout reste dans le navigateur.
        foreach (['zukomeet-appel.js', 'zukomeet-materiel.js'] as $file) {
            $script = file_get_contents(public_path('js/'.$file));
            $this->assertDoesNotMatchRegularExpression('~\b(fetch|XMLHttpRequest|sendBeacon|WebSocket|EventSource)\b~', $script, $file);
            $this->assertDoesNotMatchRegularExpression('~https?://~', $script, $file);
        }
    }

    public function test_main_script_calls_the_hooks_and_end_time_is_optional(): void
    {
        $main = file_get_contents(public_path('js/zukomeet.js'));
        foreach (["hook('init'", "hook('mediaError'", "hook('sendLimit')", "hook('effectsUi'"] as $hook) {
            $this->assertStringContainsString($hook, $main);
        }

        $appel = file_get_contents(public_path('js/zukomeet-appel.js'));
        $this->assertStringContainsString('window.ZukoAppel', $appel);
        // Fin prévue : lue si présente (chaîne ISO), sinon pas de temps restant.
        $this->assertStringContainsString('api.cfg.endsAt ?', $appel);
        $this->assertStringContainsString('Il reste 5 minutes.', $appel);
        $this->assertStringContainsString('Passer en audio seul', $appel);
    }

    public function test_check_page_offers_speaker_choice_and_permission_help(): void
    {
        $this->get('/test')->assertOk()
            ->assertSee('Tester le son')
            ->assertSee('data-speaker', false)
            ->assertSee('data-permission-help', false)
            ->assertSee('Comment autoriser ?')
            ->assertSee('js/zukomeet-materiel.js', false);
    }
}
