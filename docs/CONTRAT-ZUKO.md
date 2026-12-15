# Contrat ZUKO ↔ ZUKO Meet (v2)

Source unique des échanges entre ZUKO (`njiezm-brand-center`) et ZUKO Meet (`zukomeet`). Les deux côtés
l'implémentent à l'identique ; les tests de chaque côté simulent l'autre (`Http::fake`) avec exactement ces formes.

Secrets existants, inchangés : `ZUKOMEET_API_TOKEN` (jeton Bearer, **dans les deux sens**) et `ZUKOMEET_SHARED_KEY`
(liens de connexion unique, but `sso`). Aucun nouveau secret.

## 1. ZUKO → Meet : salles (`POST /api/v1/rooms`, existant, étendu)

Champs existants : `title`, `host_zuko_user_id`, `host_name`, `lobby`, `starts_at`, `external_ref`.
Champs ajoutés, tous facultatifs :

| Champ | Type | Rôle |
|---|---|---|
| `cohost_zuko_user_ids` | int[] (≤ 20) | Membres de l'équipe ZUKO qui entrent en co-organisateurs (droits d'organisateur, pas de salle d'attente) quand ils arrivent par connexion unique |
| `slug` | `[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])` | Salle personnelle permanente : servie aussi à `/p/{slug}` ; l'`url` renvoyée est alors `https://meet.zuko.fr/p/{slug}`. Unique : 409 `{"message": "…", "error": "slug_taken"}` si un autre organisateur l'a. Mots réservés refusés (422) : `api`, `p`, `test`, `connexion`, `deconnexion`, `reunions`, `rejoindre`, `hors-ligne`, `sante`, `admin` |
| `kind` | `appointment` \| `event` \| `personal` \| `instant` | Pour l'affichage et les évènements |
| `actions` | `[{label: string ≤ 40, url: https, icon?: string, push?: bool}]` (≤ 6) | Liens montrés à l'organisateur dans le menu de la salle et sur l'écran de fin ; `push: true` = l'organisateur peut l'afficher en grand chez les invités (ex. « Signer le devis ») |
| `events_url` | https | Où envoyer les évènements de cette salle (par défaut `ZUKO_URL` + `/api/zukomeet/v1/events`) |

Réponse inchangée + `slug`, `kind`, `cohost_zuko_user_ids`.

`external_ref` : `zuko-rdv-{id}` (rendez-vous), `zuko-event-{id}` (événement d'agenda), `zuko-project-{id}` (projet),
`zuko-user-{id}-perso` (salle personnelle). Une même référence renvoie toujours la même salle (mise à jour des champs).

## 2. Meet → ZUKO : évènements (`POST {events_url}`)

En-têtes : `Authorization: Bearer ZUKOMEET_API_TOKEN`, `Content-Type: application/json`,
`X-ZukoMeet-Event-Id: <uuid>` (idempotence : ZUKO ignore un identifiant déjà reçu).
Envoi pendant la requête qui le déclenche, délai 3 s ; en cas d'échec, mis en file (table) et renvoyé par
`schedule:run` (toutes les minutes, 10 essais, délai croissant). Seules les salles avec un `external_ref` commençant
par `zuko-` envoient des évènements.

```json
{
  "id": "uuid",
  "event": "participant.waiting",
  "at": "2027-01-12T15:02:11-04:00",
  "room": {"code": "abc-defg-hij", "external_ref": "zuko-rdv-42", "kind": "appointment", "host_zuko_user_id": 7},
  "participant": {"id": 123, "name": "Client Visio", "role": "guest", "zuko_user_id": null},
  "data": {}
}
```

`participant.role` : `host` | `cohost` | `guest`.

| `event` | Quand | `data` |
|---|---|---|
| `participant.waiting` | Un invité arrive en salle d'attente | `{}` |
| `participant.joined` | Quelqu'un entre (admis ou salle sans attente) | `{}` |
| `participant.left` | Il quitte, ou sa présence expire | `{"seconds": 1820}` (temps passé dans la réunion) |
| `room.ended` | Plus personne depuis 2 min (détecté au départ du dernier, ou par `schedule:run`) | `{"started_at": iso, "ended_at": iso, "duration_seconds": int, "participants": [{"name", "role", "zuko_user_id", "seconds"}], "guests_joined": int}` |
| `notes.saved` | L'organisateur enregistre ses notes (aussi envoyé à la fin si modifiées) | `{"notes": "texte brut ≤ 20 000", "author": "Léa Martin"}` |
| `transcript.saved` | Fin d'une réunion où les sous-titres étaient activés avec l'accord de tous | `{"language": "fr", "segments": [{"at": iso, "speaker": "Léa Martin", "role": "host", "text": "…"}]}` (≤ 200 000 caractères) |

Réponse attendue de ZUKO : `200 {"ok": true}` (ou `{"ok": true, "duplicate": true}`). Toute autre réponse = nouvel essai.

## 3. Meet : santé (`GET /api/v1/health`, jeton Bearer)

```json
{"ok": true, "app": "zukomeet", "version": "<git court ou date>", "time": iso,
 "db": true, "scheduler_last_run_at": iso|null, "backup_last_at": iso|null, "backup_age_hours": float|null,
 "turn": "metered"|"static"|"none", "outbox_pending": int, "rooms_active": int}
```

`ok` vaut false si la base ne répond pas, si le planificateur n'a pas tourné depuis 10 min, ou si la dernière
sauvegarde a plus de 36 h. ZUKO l'interroge comme il surveille ZukoMail (alerte e-mail après 3 échecs).

## 4. ZUKO → Meet : connexion unique (existant)

`GET /connexion/zuko?uid&name&email&room&expires&nonce&signature`, `room` = code **ou** `p/{slug}`.

## 5. ZukoMail → ZUKO : lien de visio (nouveau, API ZukoMail existante de ZUKO, jeton `ZUKO_API_TOKEN`)

`POST /api/zukomail/v1/users/{zukoUser}/visio` `{"mode": "personal"|"instant", "title"?: string}` →
`200 {"url": "https://meet.zuko.fr/…", "kind": "personal"|"instant"}` ; `409 {"error": "meet_disabled"}` si ZUKO Meet
n'est pas configuré ; `404` utilisateur inconnu.

## 6. ZUKO → ZukoMail : non lus (nouveau, API interne de ZukoMail, jeton `ZUKOMAIL_API_TOKEN`)

`GET /api/v1/mailboxes/{id}/summary?zuko_user_id=` → `200 {"unread": int, "recent": [{"from": "Nom <a@b>",
"subject": "…", "at": iso, "url": "https://mail.zuko.fr/…"}]}` (≤ 5 messages non lus les plus récents de la boîte
de réception ; jamais le corps du message). 404 si la boîte n'appartient pas à cet utilisateur.
