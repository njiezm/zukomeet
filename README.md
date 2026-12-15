# ZUKO Meet (meet.zuko.fr)

Visio et appels audio de ZUKO, directement dans le navigateur, sans abonnement à un service tiers.

## Ce que fait l'application

- Réunions vidéo ou audio jusqu'à 6 personnes (`ZUKOMEET_MAX_PARTICIPANTS`, 12 au plus).
- Avant d'entrer : aperçu de la caméra, choix du micro et de la caméra, option « audio seulement ».
- Pendant la réunion : micro, caméra, partage d'écran, main levée, messages à tous, liste des participants, lien d'invitation, plein écran, disposition « intervenant ».
- Réactions (👍 👏 ❤️ 😂 🎉) visibles quelques secondes chez tous ; main levée jusqu'à ce qu'on la baisse (ou que
  l'organisateur la baisse : une personne ou toutes).
- Sondage rapide de l'organisateur ou d'un co-organisateur : 2 à 5 réponses, un vote par participant, résultats en
  direct, clôture ; effacé à la fin de la réunion.
- Fichiers partagés entre participants entrés (20 Mo par fichier, programmes et scripts refusés), rangés hors du web
  et effacés à la fin de la réunion (24 h au plus).
- Sous-titres en direct (français) et compte rendu : activés par l'organisateur, avec l'accord de chaque personne
  pour sa propre voix ; transcription faite par le navigateur (Chrome, Edge). Pour une salle liée à ZUKO, le texte est
  envoyé à ZUKO à la fin (`transcript.saved`) qui en fait le résumé, puis effacé ici.
- Salle d'attente : l'organisateur fait entrer ou refuse chaque invité. Il peut aussi couper un micro, retirer quelqu'un
  ou terminer la réunion pour tous.
- Co-organisateurs (équipe ZUKO) : mêmes droits que l'organisateur, sans passer par la salle d'attente.
- Salle personnelle permanente à `/p/{nom}` : salle d'attente toujours active (son lien peut circuler).
- Notes de l'organisateur, enregistrées automatiquement et envoyées dans ZUKO.
- Liens de ZUKO dans le menu de l'organisateur (« Créer le devis »…) ; certains peuvent être montrés en grand aux
  invités avec un bouton « Ouvrir ». ZUKO peut aussi en proposer un pendant l'appel (« Signer le devis ») : les invités
  le voient en quelques secondes, l'organisateur voit qu'il a été envoyé.
- Écran de fin : durée, participants et suites à donner pour l'organisateur ; « Merci » pour les invités.
- Page **Tester mon matériel** (`/test`) : caméra, micro, haut-parleur, connexion et relais.
- Réduction du bruit (activée par défaut, réglable avant d'entrer, dans « Réglages » et sur `/test`) et flou
  d'arrière-plan : flou de la caméra si le système le propose, sinon calculé dans le navigateur (MediaPipe hébergé
  dans `public/vendor/mediapipe`, licence Apache 2.0 : l'image ne quitte jamais l'appareil).
- Application installable (PWA) avec une page hors ligne.

## Comment ça marche

Chaque participant envoie son image directement à chacun des autres (WebRTC en maillage). Le son et l'image ne passent pas par le serveur.

Le serveur ne fait que mettre les navigateurs en relation, par requêtes courtes (`POST /api/salle/{code}/sync`), sans WebSocket ni file d'attente : il fonctionne sur un hébergement mutualisé (o2switch).

La qualité d'envoi baisse automatiquement quand il y a plus de monde. Au-delà de 6 personnes, il faudrait un serveur de mixage (SFU), voir plus bas.

Réseaux d'entreprise stricts : sans relais TURN, environ 10 à 15 % des appels peuvent ne pas se connecter. Relais
pris en charge, dans cet ordre :

1. **Metered (Open Relay)** : `ZUKOMEET_TURN_METERED_DOMAIN` (ex. `zukomeet.metered.live`) et
   `ZUKOMEET_TURN_METERED_API_KEY`. Le serveur demande la liste des relais à Metered, la garde 4 heures et la donne aux
   navigateurs ;
2. relais fixe : `ZUKOMEET_TURN_URLS`, `ZUKOMEET_TURN_USERNAME`, `ZUKOMEET_TURN_CREDENTIAL` (coturn…) ;
3. sans relais : connexion directe seule (STUN).

Metered en panne : repli silencieux sur 2 puis 3, noté dans le journal. Pas à pas : `docs/DEPLOIEMENT-O2SWITCH.md`, étape 13.

## Liaison avec ZUKO

Contrat complet : `docs/CONTRAT-ZUKO.md` (avec les précisions propres à ZUKO Meet à la fin).

- **Connexion unique** : `GET /connexion/zuko?uid=&name=&email=&room=&expires=&nonce=&signature=`. Le lien est signé en HMAC-SHA256 avec `ZUKOMEET_SHARED_KEY` (but `sso`), valable deux minutes et une seule fois. Même format que les liens ZUKO ↔ ZukoMail. `room` : code de la salle ou `p/{slug}`.
- **API** (en-tête `Authorization: Bearer ZUKOMEET_API_TOKEN`) :
  - `POST /api/v1/rooms`, avec `title`, `host_zuko_user_id`, `host_name`, `lobby`, `starts_at`, `external_ref`, et
    facultativement `cohost_zuko_user_ids`, `slug`, `kind`, `actions`, `events_url`. Renvoie `code`, `url`, `slug`,
    `kind`, `cohost_zuko_user_ids`. Une même `external_ref` renvoie toujours la même salle.
  - `GET /api/v1/rooms/{code}` donne les personnes présentes et celles qui attendent.
  - `POST /api/v1/rooms/{external_ref}/actions` : lien proposé pendant la réunion (`label`, `url` https sur le
    domaine de ZUKO, `icon`, `push`) ; 409 si aucun invité n'est là.
  - `GET /api/v1/health` : état de la base, du cron, de la dernière sauvegarde, du relais et des évènements en attente.
- **Évènements vers ZUKO** (salles dont `external_ref` commence par `zuko-`) : `participant.waiting`,
  `participant.joined`, `participant.left`, `room.ended`, `notes.saved`, `transcript.saved` (compte rendu, si les sous-titres ont été activés).
  Envoyés tout de suite ; en cas d'échec, renvoyés par le cron (10 essais). Fin de réunion : « Quitter » du dernier
  présent, « Terminer pour tous », ou plus personne depuis 2 minutes.

Seules les personnes venues de ZUKO créent des réunions ; tout le monde peut rejoindre avec le lien.

## Installation

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env && php artisan key:generate
# Renseigner DB_*, APP_URL=https://meet.zuko.fr, ZUKOMEET_API_TOKEN, ZUKOMEET_SHARED_KEY
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

Le site doit être en **https** : sans https, les navigateurs refusent l'accès à la caméra et au micro.

**Cron obligatoire** : `/usr/local/bin/php artisan schedule:run` chaque minute. Il note son passage (santé), constate
les départs et la fin des réunions, renvoie à ZUKO les évènements en attente, fait la sauvegarde quotidienne et le
ménage. Sans lui, ZUKO n'apprend pas la fin des réunions et il n'y a aucune sauvegarde.

**Sauvegarde** : chaque jour à 03:15 (heure de Paris), base PostgreSQL (`pg_dump`) compressée et chiffrée avec
`APP_KEY`, dans `ZUKOMEET_BACKUP_PATH`, gardée 14 jours. Gardez une copie d'`APP_KEY` hors du serveur.

Commandes :

- `php artisan zukomeet:salle "Titre"` crée une salle et affiche son lien.
- `php artisan zukomeet:sauvegarder` sauvegarde la base tout de suite.
- `php artisan zukomeet:restaurer [fichier]` déchiffre une sauvegarde en fichier `.dump` vérifié, pour `pg_restore`.
- `php artisan zukomeet:evenements` constate départs et fins de réunion, renvoie les évènements en attente.
- `php artisan zukomeet:nettoyer` supprime les salles inactives depuis 30 jours, les vieux messages et les vieux évènements.
- `php artisan zukomeet:fichiers` supprime les fichiers de réunion de plus de 24 h (chaque heure, par le cron).
- `php artisan zukomeet:transcriptions` efface les sous-titres et comptes rendus de plus de 7 jours (chaque heure).

## Tests

```bash
php artisan test
```

Les tests utilisent SQLite en mémoire et interdisent tout appel HTTP réel (ZUKO et Metered sont simulés).
