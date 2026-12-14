# ZUKO Meet (meet.zuko.fr)

Visio et appels audio de ZUKO, directement dans le navigateur, sans abonnement à un service tiers.

## Ce que fait l'application

- Réunions vidéo ou audio jusqu'à 6 personnes (`ZUKOMEET_MAX_PARTICIPANTS`, 12 au plus).
- Avant d'entrer : aperçu de la caméra, choix du micro et de la caméra, option « audio seulement ».
- Pendant la réunion : micro, caméra, partage d'écran, main levée, messages à tous, liste des participants, lien d'invitation, plein écran, disposition « intervenant ».
- Salle d'attente : l'organisateur fait entrer ou refuse chaque invité. Il peut aussi couper un micro ou retirer quelqu'un.
- Application installable (PWA) avec une page hors ligne.

## Comment ça marche

Chaque participant envoie son image directement à chacun des autres (WebRTC en maillage). Le son et l'image ne passent pas par le serveur.

Le serveur ne fait que mettre les navigateurs en relation, par requêtes courtes (`POST /api/salle/{code}/sync`), sans WebSocket ni file d'attente : il fonctionne sur un hébergement mutualisé (o2switch).

La qualité d'envoi baisse automatiquement quand il y a plus de monde. Au-delà de 6 personnes, il faudrait un serveur de mixage (SFU), voir plus bas.

Réseaux d'entreprise stricts : sans relais TURN, environ 10 à 15 % des appels peuvent ne pas se connecter. Renseignez `ZUKOMEET_TURN_*` avec un relais gratuit (par exemple Open Relay de Metered) ou un coturn installé sur une petite machine.

## Liaison avec ZUKO

- **Connexion unique** : `GET /connexion/zuko?uid=&name=&email=&room=&expires=&nonce=&signature=`. Le lien est signé en HMAC-SHA256 avec `ZUKOMEET_SHARED_KEY` (but `sso`), valable deux minutes et une seule fois. Même format que les liens ZUKO ↔ ZukoMail.
- **API** (en-tête `Authorization: Bearer ZUKOMEET_API_TOKEN`) :
  - `POST /api/v1/rooms`, avec `title`, `host_zuko_user_id`, `host_name`, `lobby`, `starts_at`, `external_ref`. Renvoie `code` et `url`. Une même `external_ref` (un rendez-vous) renvoie toujours la même salle.
  - `GET /api/v1/rooms/{code}` donne les personnes présentes et celles qui attendent.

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

Tâche planifiée facultative (cron) : `php artisan schedule:run` chaque minute, qui lance `zukomeet:nettoyer` une fois par jour. Sans cron, les vieux messages de mise en relation sont quand même effacés au fil de l'eau.

Commandes :

- `php artisan zukomeet:salle "Titre"` crée une salle et affiche son lien.
- `php artisan zukomeet:nettoyer` supprime les salles inactives depuis 30 jours et les vieux messages.

## Tests

```bash
php artisan test
```
