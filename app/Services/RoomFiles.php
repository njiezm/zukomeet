<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\Room;
use App\Models\RoomFile;
use App\Models\Signal;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fichiers envoyés pendant une réunion : rangés hors du web (disque « meet-files »), sans extension et sous un
 * nom aléatoire, servis seulement aux participants entrés par une route contrôlée, effacés à la fin de la
 * réunion et au plus tard après 24 h (zukomeet:fichiers).
 *
 * Refusés : exécutables, scripts, pages web, macros, selon l'extension ET le contenu réel (type détecté et
 * premiers octets). Volume plafonné par fichier, par salle et au total (hébergement mutualisé).
 */
class RoomFiles
{
    /** Extensions refusées (exécutables, scripts, installateurs, raccourcis, pages web, documents à macros). */
    public const BLOCKED_EXTENSIONS = [
        'exe', 'com', 'bat', 'cmd', 'scr', 'pif', 'cpl', 'msi', 'msp', 'mst', 'msc', 'dll', 'sys', 'drv', 'ocx',
        'vbs', 'vbe', 'js', 'jse', 'mjs', 'cjs', 'ws', 'wsf', 'wsh', 'wsc', 'ps1', 'ps1xml', 'ps2', 'psc1', 'psm1', 'psd1',
        'hta', 'lnk', 'url', 'scf', 'inf', 'reg', 'gadget', 'application', 'appref-ms', 'appx', 'appxbundle', 'msix',
        'msixbundle', 'jar', 'jnlp', 'class', 'apk', 'aab', 'xapk', 'ipa', 'dmg', 'pkg', 'mpkg', 'app', 'command',
        'tool', 'workflow', 'action', 'scpt', 'applescript', 'deb', 'rpm', 'run', 'bin', 'elf', 'out', 'so', 'dylib',
        'sh', 'bash', 'zsh', 'csh', 'ksh', 'fish', 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
        'pht', 'phps', 'pl', 'pm', 'cgi', 'py', 'pyc', 'pyo', 'pyw', 'rb', 'lua', 'asp', 'aspx', 'jsp', 'jspx',
        'html', 'htm', 'xhtml', 'shtml', 'mht', 'mhtml', 'svg', 'svgz', 'xml', 'xsl', 'swf', 'htaccess',
        'docm', 'dotm', 'xlsm', 'xltm', 'xlam', 'xla', 'pptm', 'potm', 'ppam', 'ppsm', 'sldm', 'iso', 'img', 'vhd', 'vhdx',
    ];

    /** Types réels refusés (détectés sur le contenu, pas sur le nom). */
    public const BLOCKED_MIME_PATTERNS = [
        '~^application/(x-)?(ms)?dos-?exec~', '~^application/x-msdownload~', '~^application/vnd\.microsoft\.portable-executable~',
        '~^application/x-(executable|elf|sharedlib|mach-?o|mach-binary|pie-executable|object|coredump)~',
        '~^application/x-(ms-)?(msi|installer)~', '~^application/x-ole-storage$~',
        '~^application/(x-)?(java-archive|java-vm|jar)~', '~^application/vnd\.android\.package-archive~',
        '~^(text|application)/(x-)?(php|httpd-php|sh|shellscript|csh|perl|python|ruby|lua|tcl|bat|msdos-program)~',
        '~^(text|application)/(x-)?(javascript|ecmascript|jscript|vbscript)~',
        '~^text/html~', '~^application/xhtml~', '~^image/svg~', '~^application/hta~', '~^application/x-shockwave-flash~',
        '~^application/vnd\.ms-(word|excel|powerpoint)\.[a-z]*macroenabled~i', '~^application/x-apple-diskimage~',
    ];

    public function disk(): Filesystem
    {
        return Storage::disk('meet-files');
    }

    public function enabled(): bool
    {
        return (bool) config('zukomeet.files.enabled');
    }

    public function maxBytes(): int
    {
        return max(1, (int) config('zukomeet.files.max_mb')) * 1024 * 1024;
    }

    /** Nom montré et proposé au téléchargement : sans chemin, sans caractères de contrôle ni d'inversion. */
    public static function cleanName(string $name): string
    {
        if (! mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'Windows-1252');
        }
        // Sans chemin : seulement ce qui suit la dernière barre (« C:\Users\…\devis.pdf », « ../../x »).
        $name = str_replace('\\', '/', $name);
        $slash = strrpos($name, '/');
        if ($slash !== false) {
            $name = substr($name, $slash + 1);
        }
        // Caractères de contrôle, zéros de largeur, inversions de sens d'écriture (nom « …fdp.exe » affiché « …exe.pdf »).
        $name = preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $name) ?? '';
        $name = preg_replace('/[<>:"|?*\/]+/u', '_', $name) ?? '';
        $name = rtrim(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), ' .');

        $extension = Str::lower(pathinfo($name, PATHINFO_EXTENSION));
        $base = pathinfo($name, PATHINFO_FILENAME);
        if (! preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
            $extension = '';
            $base = $name;
        }
        $base = trim(mb_substr(trim($base, ' .'), 0, 120), ' .');
        if ($base === '') {
            $base = 'fichier';
        }

        return $extension === '' ? $base : $base.'.'.$extension;
    }

    /**
     * Range le fichier, l'annonce aux autres participants et le renvoie.
     *
     * @throws ValidationException
     */
    public function store(Room $room, Participant $from, UploadedFile $file): RoomFile
    {
        $name = self::cleanName((string) $file->getClientOriginalName());
        $size = (int) $file->getSize();
        $this->check($room, $file, $name, $size);

        $uuid = (string) Str::uuid();
        $path = $room->id.'/'.$uuid;
        $this->disk()->putFileAs((string) $room->id, $file, $uuid);

        $row = RoomFile::query()->create([
            'public_id' => $uuid,
            'room_id' => $room->id,
            'participant_id' => $from->id,
            'uploader' => $from->name,
            'name' => $name,
            'path' => $path,
            'size' => $size,
            'mime' => Str::limit((string) $file->getMimeType(), 115, ''),
        ]);
        $this->announce($room, $from, ['action' => 'added'] + $row->toPublic());

        return $row;
    }

    public function delete(Room $room, Participant $by, RoomFile $file): void
    {
        $this->disk()->delete($file->path);
        $file->delete();
        $this->announce($room, $by, ['action' => 'removed', 'id' => $file->public_id]);
    }

    /** Fin de la réunion : plus aucun fichier pour cette salle. */
    public function purgeRoom(Room $room): int
    {
        $count = 0;
        foreach (RoomFile::query()->where('room_id', $room->id)->get() as $file) {
            $this->disk()->delete($file->path);
            $file->delete();
            $count++;
        }
        $this->disk()->deleteDirectory((string) $room->id);

        return $count;
    }

    /**
     * Planificateur : fichiers de plus de keep_hours, et fichiers du disque sans ligne en base (salle
     * supprimée, envoi interrompu), passée une heure. @return array{expired: int, orphans: int}
     */
    public function purgeExpired(): array
    {
        $expired = 0;
        $limit = now()->subHours(max(1, (int) config('zukomeet.files.keep_hours')));
        RoomFile::query()->where('created_at', '<', $limit)->orderBy('id')->chunkById(200, function ($files) use (&$expired) {
            foreach ($files as $file) {
                $this->disk()->delete($file->path);
                $file->delete();
                $expired++;
            }
        });

        $orphans = 0;
        $disk = $this->disk();
        $known = RoomFile::query()->pluck('path')->flip();
        $old = now()->subHour()->getTimestamp();
        foreach ($disk->allFiles() as $path) {
            if (! isset($known[$path]) && $disk->lastModified($path) < $old) {
                $disk->delete($path);
                $orphans++;
            }
        }
        foreach ($disk->directories() as $dir) {
            if ($disk->allFiles($dir) === []) {
                $disk->deleteDirectory($dir);
            }
        }

        return ['expired' => $expired, 'orphans' => $orphans];
    }

    /** @throws ValidationException */
    private function check(Room $room, UploadedFile $file, string $name, int $size): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['file' => $message]);

        if ($size <= 0) {
            $fail('Ce fichier est vide.');
        }
        if ($size > $this->maxBytes()) {
            $fail('Fichier trop lourd : '.config('zukomeet.files.max_mb').' Mo au plus.');
        }

        // Toutes les extensions du nom (« devis.pdf.exe », « photo.php.jpg ») et le type réel du contenu.
        $parts = array_slice(explode('.', Str::lower((string) $file->getClientOriginalName())), 1);
        $parts[] = Str::lower(pathinfo($name, PATHINFO_EXTENSION));
        if (array_intersect($parts, self::BLOCKED_EXTENSIONS) !== []) {
            $fail('Ce type de fichier n\'est pas accepté (programmes, scripts et pages web sont refusés).');
        }
        $mime = Str::lower((string) $file->getMimeType());
        foreach (self::BLOCKED_MIME_PATTERNS as $pattern) {
            if (preg_match($pattern, $mime)) {
                $fail('Ce type de fichier n\'est pas accepté (programmes, scripts et pages web sont refusés).');
            }
        }
        if ($this->looksExecutable((string) $file->getRealPath())) {
            $fail('Ce type de fichier n\'est pas accepté (programmes, scripts et pages web sont refusés).');
        }

        $roomMax = max(1, (int) config('zukomeet.files.room_max_mb')) * 1024 * 1024;
        if ((int) RoomFile::query()->where('room_id', $room->id)->sum('size') + $size > $roomMax) {
            $fail('Cette réunion a atteint sa limite de '.config('zukomeet.files.room_max_mb').' Mo de fichiers : supprimez-en un, ou partagez un lien.');
        }
        $totalMax = max(1, (int) config('zukomeet.files.total_max_mb')) * 1024 * 1024;
        $free = @disk_free_space(storage_path('app'));
        if ((int) RoomFile::query()->sum('size') + $size > $totalMax
            || ($free !== false && $free - $size < (int) config('zukomeet.files.min_free_mb') * 1024 * 1024)) {
            $fail('L\'espace réservé aux fichiers est plein pour le moment. Réessayez plus tard, ou partagez un lien.');
        }
    }

    /** Premiers octets d'un programme ou d'un script, quel que soit le nom : MZ (Windows), ELF, Mach-O, « #! », « <?php ». */
    private function looksExecutable(string $path): bool
    {
        $head = $path !== '' && is_readable($path) ? (string) file_get_contents($path, false, null, 0, 512) : '';
        $head = ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head);

        return str_starts_with($head, 'MZ') || str_starts_with($head, "\x7FELF") || str_starts_with($head, '#!')
            || in_array(substr($head, 0, 4), ["\xFE\xED\xFA\xCE", "\xFE\xED\xFA\xCF", "\xCE\xFA\xED\xFE", "\xCF\xFA\xED\xFE", "\xCA\xFE\xBA\xBE"], true)
            || stripos($head, '<?php') !== false || preg_match('/^<\?(?!xml)/', $head) === 1
            || preg_match('~^<(!doctype\s+html|html|script|svg)[\s>]~i', $head) === 1;
    }

    private function announce(Room $room, Participant $from, array $data): void
    {
        Signal::query()->create([
            'room_id' => $room->id,
            'from_participant_id' => $from->id,
            'to_participant_id' => null,
            'type' => 'file',
            'payload' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
