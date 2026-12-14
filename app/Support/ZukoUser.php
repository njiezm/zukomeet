<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Personne connectée depuis ZUKO (connexion unique), gardée en session :
 * ['uid' => int, 'name' => string, 'email' => ?string]. Seules ces personnes
 * créent des réunions ; tout le monde peut rejoindre avec le lien.
 */
class ZukoUser
{
    public const KEY = 'zuko_user';

    /** @return array{uid: int, name: string, email: ?string}|null */
    public static function get(Request $request): ?array
    {
        $user = $request->session()->get(self::KEY);

        return is_array($user) && isset($user['uid']) ? $user : null;
    }

    public static function put(Request $request, int $uid, string $name, ?string $email): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::KEY, ['uid' => $uid, 'name' => $name, 'email' => $email]);
    }

    public static function forget(Request $request): void
    {
        $request->session()->forget(self::KEY);
        $request->session()->regenerate();
    }
}
