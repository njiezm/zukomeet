<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\IdentifiesParticipant;
use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomFile;
use App\Services\RoomFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Fichiers de la réunion (/api/salle/{code}/fichiers) : réservés aux participants entrés de CETTE salle
 * (en-têtes X-Participant et X-Participant-Token, comme la signalisation). Jamais servis depuis public :
 * téléchargement en pièce jointe, type neutre, « nosniff ».
 */
class RoomFileController extends Controller
{
    use IdentifiesParticipant;

    public function __construct(private readonly RoomFiles $files) {}

    public function index(Request $request, Room $room): JsonResponse
    {
        $me = $this->admitted($request, $room);

        return response()->json([
            'files' => RoomFile::query()->where('room_id', $room->id)->orderBy('id')->get()->map->toPublic($me)->all(),
            'max_mb' => (int) config('zukomeet.files.max_mb'),
        ]);
    }

    public function store(Request $request, Room $room): JsonResponse
    {
        abort_unless($this->files->enabled(), 404);
        $me = $this->admitted($request, $room);
        // Fichier absent : souvent plus lourd que ce que PHP accepte (upload_max_filesize) ; même message.
        $request->validate(['file' => ['required', 'file']], [
            'file.required' => 'Fichier trop lourd ou envoi interrompu : '.config('zukomeet.files.max_mb').' Mo au plus.',
            'file.file' => 'Fichier trop lourd ou envoi interrompu : '.config('zukomeet.files.max_mb').' Mo au plus.',
            'file.uploaded' => 'Fichier trop lourd ou envoi interrompu : '.config('zukomeet.files.max_mb').' Mo au plus.',
        ]);

        $file = $this->files->store($room, $me, $request->file('file'));

        return response()->json(['file' => $file->toPublic($me)], 201);
    }

    public function show(Request $request, Room $room, string $file): BinaryFileResponse
    {
        $this->admitted($request, $room);
        $row = $this->find($room, $file);
        $disk = $this->files->disk();
        abort_unless($disk->exists($row->path), 404);

        $response = response()->download($disk->path($row->path), $row->name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
        $response->headers->set('Content-Type', 'application/octet-stream');

        return $response;
    }

    public function destroy(Request $request, Room $room, string $file): JsonResponse
    {
        $me = $this->admitted($request, $room);
        $row = $this->find($room, $file);
        abort_unless($me->isOrganizer() || $row->participant_id === $me->id, 403, 'Seul l\'auteur ou l\'organisateur peut retirer ce fichier.');
        $this->files->delete($room, $me, $row);

        return response()->json(['deleted' => true]);
    }

    private function find(Room $room, string $id): RoomFile
    {
        return RoomFile::query()->where('room_id', $room->id)->where('public_id', $id)->firstOrFail();
    }
}
