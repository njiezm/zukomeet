<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Services\IceServers;
use App\Support\ZukoUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HomeController extends Controller
{
    public function index(Request $request): View
    {
        $user = ZukoUser::get($request);

        return view('home', [
            'user' => $user,
            'rooms' => $user === null ? collect() : Room::query()
                ->where('host_zuko_user_id', $user['uid'])
                ->latest('last_activity_at')->limit(8)->get(),
        ]);
    }

    /** « Tester mon matériel » : caméra, micro, haut-parleur et connexion, sans entrer dans une réunion. */
    public function test(Request $request, IceServers $ice): View
    {
        // Venu de l'aperçu d'une réunion : bouton « Retour à la réunion ».
        $back = Room::findByReference((string) $request->query('salle'))?->url();

        return view('test', [
            'back' => $back,
            'config' => ['iceServers' => $ice->forBrowsers(), 'ping' => url('/up')],
        ]);
    }

    /** « Rejoindre » : code de salle ou lien complet collé. */
    public function join(Request $request): RedirectResponse
    {
        $room = Room::findByReference((string) $request->input('code'));
        if ($room !== null) {
            return redirect()->to($room->url());
        }

        return back()->withInput()->withErrors(['code' => 'Aucune réunion ne correspond à ce code. Vérifiez-le auprès de la personne qui vous a invité.']);
    }
}
