<?php

namespace App\Http\Controllers;

use App\Models\Room;
use App\Services\IceServers;
use App\Support\ZukoUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
        $room = Str::lower((string) $request->query('salle'));
        $back = Room::looksLikeCode($room) ? url('/'.$room) : null;

        return view('test', [
            'back' => $back,
            'config' => ['iceServers' => $ice->forBrowsers(), 'ping' => url('/up')],
        ]);
    }

    /** « Rejoindre » : code de salle ou lien complet collé. */
    public function join(Request $request): RedirectResponse
    {
        $value = Str::lower(trim((string) $request->input('code')));
        if (preg_match('~([a-z]{3}-[a-z]{4}-[a-z]{3})~', $value, $m) && Room::query()->where('code', $m[1])->exists()) {
            return redirect()->route('rooms.show', $m[1]);
        }

        return back()->withInput()->withErrors(['code' => 'Aucune réunion ne correspond à ce code. Vérifiez-le auprès de la personne qui vous a invité.']);
    }
}
