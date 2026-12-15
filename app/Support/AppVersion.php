<?php

namespace App\Support;

/**
 * Version déployée : ZUKOMEET_VERSION si renseignée, sinon le commit git court (lu dans .git, sans lancer git),
 * sinon la date du composer.lock.
 */
class AppVersion
{
    public static function get(): string
    {
        $forced = (string) config('zukomeet.version');
        if ($forced !== '') {
            return $forced;
        }

        return self::gitCommit(base_path('.git')) ?? date('Y-m-d', (int) @filemtime(base_path('composer.lock')) ?: time());
    }

    private static function gitCommit(string $git): ?string
    {
        $head = @file_get_contents($git.'/HEAD');
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        if (! str_starts_with($head, 'ref: ')) {
            return preg_match('/^[0-9a-f]{40}$/', $head) ? substr($head, 0, 7) : null;
        }

        $ref = substr($head, 5);
        $hash = @file_get_contents($git.'/'.$ref);
        if ($hash === false) {
            // Références rangées dans packed-refs après un « git gc » ou un clone.
            foreach (@file($git.'/packed-refs', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (str_ends_with($line, ' '.$ref)) {
                    $hash = strtok($line, ' ');
                    break;
                }
            }
        }

        return is_string($hash) && preg_match('/^[0-9a-f]{40}/', trim($hash)) ? substr(trim($hash), 0, 7) : null;
    }
}
