<?php

namespace App\Http\Controllers;

use App\Models\Room;
use Illuminate\Http\Response;

/**
 * Fichier agenda d'une réunion programmée (GET /{code}/agenda.ics, contrat § 9) : iCalendar (RFC 5545)
 * avec un seul évènement, UID stable (le même fichier téléchargé deux fois met à jour le même rendez-vous),
 * heures en UTC, fin = ends_at ou une heure après le début.
 */
class CalendarController extends Controller
{
    public function __invoke(Room $room): Response
    {
        abort_if($room->starts_at === null, 404);

        $url = $room->url();
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//ZUKO//ZUKO Meet//FR',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:'.$room->code.'@'.(parse_url(url('/'), PHP_URL_HOST) ?: 'meet.zuko.fr'),
            'DTSTAMP:'.self::utc($room->updated_at ?? now()),
            'DTSTART:'.self::utc($room->starts_at),
            'DTEND:'.self::utc($room->calendarEnd()),
            'SUMMARY:'.self::text($room->label()),
            'DESCRIPTION:'.self::text("Réunion en visio ZUKO Meet.\nPour la rejoindre, ouvrez ce lien : ".$url),
            'LOCATION:'.self::text($url),
            'URL:'.$url,
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return response(implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n", 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="reunion-'.$room->code.'.ics"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-cache, private',
        ]);
    }

    private static function utc(\DateTimeInterface $at): string
    {
        return \Illuminate\Support\Carbon::instance($at)->utc()->format('Ymd\THis\Z');
    }

    /** Texte (RFC 5545 § 3.3.11) : \ ; , échappés, retours à la ligne en « \n ». */
    public static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\\,', '\\n'], $value);
    }

    /** Lignes pliées à 75 octets (RFC 5545 § 3.1), sans couper un caractère UTF-8. */
    public static function fold(string $line): string
    {
        $out = [];
        $current = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $out[] = $current;
                $current = ' ';
                $limit = 75;
            }
            $current .= $char;
        }
        $out[] = $current;

        return implode("\r\n", $out);
    }
}
