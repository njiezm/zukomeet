<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Signal extends Model
{
    public const UPDATED_AT = null;

    // description : offre ou réponse WebRTC ; candidate : candidat réseau (à une personne) ;
    // chat : message écrit (à tous) ; mute : l'organisateur demande de couper le micro (à une personne) ;
    // push : lien de ZUKO que l'organisateur montre en grand aux invités (créé par le serveur seulement) ;
    // reaction : réaction rapide (à tous, une des REACTIONS) ; lower : l'organisateur baisse la main d'un
    // participant (créé par le serveur) ; poll : sondage créé, vote ou clôture (créé par le serveur) ;
    // file : fichier partagé ou retiré (créé par le serveur) ; caption : ligne de sous-titres (à tous, seulement
    // d'un participant qui a accepté la transcription, quand l'organisateur a activé les sous-titres) ;
    // action : liste des liens de ZUKO mise à jour pendant la réunion (aux organisateurs, créé par le serveur).
    // board : tableau blanc (traits, annulation, tout effacer, ouverture), vérifié et refait par App\Services\Whiteboard.
    // Sans expéditeur (from_participant_id nul) : envoyé par ZUKO via l'API, lu par tous les destinataires.
    public const TYPES = ['description', 'candidate', 'chat', 'mute', 'push', 'reaction', 'lower', 'poll', 'file', 'caption', 'action', 'board'];

    /** Envoyés seulement par le serveur : refusés quand un navigateur les envoie lui-même. */
    public const SERVER_ONLY = ['push', 'lower', 'poll', 'file', 'action'];

    /** Réactions possibles (clé envoyée → 👍 👏 ❤️ 😂 🎉). */
    public const REACTIONS = ['thumbs', 'clap', 'heart', 'laugh', 'party'];

    /** Réactions acceptées au plus par échange d'un navigateur (le reste est ignoré). */
    public const MAX_REACTIONS_PER_SYNC = 3;

    protected $fillable = ['room_id', 'from_participant_id', 'to_participant_id', 'type', 'payload'];

    public function from(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'from_participant_id');
    }
}
