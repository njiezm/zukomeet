<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_check_page_is_public_and_has_the_ice_servers(): void
    {
        $this->get('/test')->assertOk()
            ->assertSee('Tester mon matériel')
            ->assertSee('Caméra')->assertSee('Micro')->assertSee('Haut-parleur')->assertSee('Connexion')
            ->assertSee('stun:stun.l.google.com:19302', false)
            ->assertSee('js/zukomeet-test.js', false)
            ->assertDontSee('Retour à la réunion');
    }

    public function test_coming_back_to_the_meeting(): void
    {
        $room = $this->room();
        $this->get('/test?salle='.$room->code)->assertSee('Retour à la réunion')->assertSee(url('/'.$room->code), false);
        $this->get('/test?salle=https://ailleurs.example')->assertDontSee('Retour à la réunion');
    }

    public function test_home_and_prejoin_link_to_the_check_page(): void
    {
        $room = $this->room();
        $this->get('/')->assertSee(url('/test'), false);
        $this->get('/'.$room->code)->assertSee(url('/test').'?salle='.$room->code, false);
    }
}
