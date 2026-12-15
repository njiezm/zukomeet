<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Signal extends Model
{
    public const UPDATED_AT = null;

    // description : offre ou réponse WebRTC ; candidate : candidat réseau (à une personne) ;
    // chat : message écrit (à tous) ; mute : l'organisateur demande de couper le micro (à une personne) ;
    // push : lien de ZUKO que l'organisateur montre en grand aux invités (créé par le serveur seulement).
    public const TYPES = ['description', 'candidate', 'chat', 'mute', 'push'];

    protected $fillable = ['room_id', 'from_participant_id', 'to_participant_id', 'type', 'payload'];

    public function from(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'from_participant_id');
    }
}
