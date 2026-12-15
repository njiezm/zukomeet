<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Services\SignedLink;
use App\Support\ZukoUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /**
     * Connexion unique depuis ZUKO : lien signé (clé partagée ZUKOMEET_SHARED_KEY),
     * valable deux minutes et une seule fois. Paramètres : uid, name, email, et
     * facultativement room (code de la salle à ouvrir, ou « p/{slug} »).
     */
    public function fromZuko(Request $request, SignedLink $links): RedirectResponse
    {
        $link = $links->verify('sso', $request->query());
        $uid = (int) ($link['uid'] ?? 0);
        $name = trim(Str::limit((string) ($link['name'] ?? ''), 80, ''));

        if ($link === null || $uid <= 0 || $name === '') {
            return redirect()->route('home')
                ->with('status', 'Ce lien de connexion a expiré ou a déjà servi. Rouvrez ZUKO Meet depuis ZUKO.');
        }

        ZukoUser::put($request, $uid, $name, isset($link['email']) ? (string) $link['email'] : null);

        // room : code de la salle, ou « p/{slug} » pour une salle personnelle.
        $room = Room::findByReference((string) ($link['room'] ?? ''));
        if ($room !== null) {
            return redirect()->to($room->url());
        }

        return redirect()->route('home');
    }

    public function logout(Request $request): RedirectResponse
    {
        ZukoUser::forget($request);

        return redirect()->route('home')->with('status', 'Vous êtes déconnecté de ZUKO Meet.');
    }
}
