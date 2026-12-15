# Mettre ZUKO Meet en ligne sur o2switch (meet.zuko.fr)

ZUKO est déjà sur ce compte o2switch (`~/zuko.fr/panel-njiezm`). ZUKO Meet s'installe à côté, sur le même compte,
dans son propre dossier et avec sa propre base. Compter une heure, propagation du certificat comprise.

Ordre : sous-domaine → https → base PostgreSQL → code → `.env` → migrations → **cron** → test seul → branchement ZUKO →
test de bout en bout → relais TURN (Metered) → sauvegarde et santé.

---

## 1. Créer le sous-domaine (cPanel)

1. cPanel → **Domaines** → **Créer un nouveau domaine**.
2. Domaine : `meet.zuko.fr`.
3. **Décocher** « Partager la racine du document » et mettre comme racine : `meet.zuko.fr/public`
   (le site doit servir le dossier `public` de Laravel, jamais la racine du projet).
4. Valider.

Si la zone DNS de `zuko.fr` est chez o2switch (c'est le cas si ZUKO et les boîtes `@zuko.fr` y sont), l'enregistrement DNS
est créé tout seul. Sinon, ajouter chez le fournisseur DNS un enregistrement `A` `meet` → adresse IP du serveur o2switch
(visible dans cPanel, colonne de droite « Adresse IP partagée »).

Vérifier depuis le PC : `nslookup meet.zuko.fr` doit renvoyer l'IP du serveur.

## 2. Activer le https

Obligatoire : sans https, les navigateurs refusent la caméra et le micro.

1. cPanel → **Statut SSL/TLS** (ou « Let's Encrypt SSL » selon l'interface).
2. Cocher `meet.zuko.fr` (et `www.meet.zuko.fr` s'il apparaît) → **Exécuter AutoSSL**.
3. Attendre quelques minutes, puis ouvrir `https://meet.zuko.fr` : le cadenas doit être vert (page vide ou erreur 500 à ce stade, c'est normal).

## 3. Version de PHP

cPanel → **Sélectionner une version de PHP** (ou MultiPHP Manager) → `meet.zuko.fr` → **PHP 8.3** (8.2 minimum).
Extensions à cocher si elles ne le sont pas : `pdo_pgsql`, `pgsql`, `mbstring`, `openssl`, `intl`, `fileinfo`, `curl`.

## 4. Base PostgreSQL

1. cPanel → **Bases de données PostgreSQL**.
2. Créer la base : `zukomeet` (cPanel la préfixe : `<utilisateur>_zukomeet`).
3. Créer un utilisateur : `zukomeet` (→ `<utilisateur>_zukomeet`) avec un mot de passe généré, à noter.
4. « Ajouter un utilisateur à une base de données » : cet utilisateur, cette base, **tous les privilèges**.

## 5. Accès SSH

1. cPanel → **Autorisation SSH** (outil o2switch) : ajouter l'IP de ta connexion actuelle (sinon la connexion SSH est refusée).
2. Depuis le PC : `ssh <utilisateur>@<serveur o2switch>` (même identifiant et mot de passe que cPanel).

## 6. Récupérer le code

Le dépôt `njiezm/zukomeet` est privé : le serveur a besoin d'une clé de déploiement (lecture seule).

```bash
ssh-keygen -t ed25519 -C "o2switch zukomeet" -f ~/.ssh/zukomeet_deploy -N ""
cat ~/.ssh/zukomeet_deploy.pub
```

Copier la clé affichée dans GitHub → dépôt `zukomeet` → **Settings → Deploy keys → Add deploy key** (sans écriture). Puis :

```bash
cat >> ~/.ssh/config <<'EOF'
Host github-zukomeet
    HostName github.com
    User git
    IdentityFile ~/.ssh/zukomeet_deploy
EOF
cd ~
# Le dossier meet.zuko.fr a été créé vide par cPanel (étape 1) : on le remplace par le dépôt.
rmdir meet.zuko.fr/public meet.zuko.fr 2>/dev/null
git clone git@github-zukomeet:njiezm/zukomeet.git meet.zuko.fr
cd ~/meet.zuko.fr
```

(Si `rmdir` échoue parce que cPanel a mis des fichiers dans le dossier, regarder ce qu'ils contiennent, puis les déplacer
ailleurs avant le `git clone`.)

## 7. Dépendances PHP

Toujours `/usr/local/bin/php`, jamais `php` seul (c'est le binaire CGI chez o2switch : voir l'incident décrit dans ZUKO,
`docs/SURVEILLANCE-ET-SAUVEGARDES.md`).

```bash
cd ~/meet.zuko.fr
/usr/local/bin/php -v                      # doit afficher 8.2 ou plus, et « (cli) »
composer --version                        # Composer est normalement installé chez o2switch
/usr/local/bin/php $(which composer) install --no-dev --optimize-autoloader
```

Si `composer --version` répond « command not found » :

```bash
curl -sS https://getcomposer.org/installer | /usr/local/bin/php
/usr/local/bin/php composer.phar install --no-dev --optimize-autoloader
```

Aucune compilation de CSS ou de JS : tout est déjà dans `public/` (pas de Node sur le serveur).

## 8. Fichier `.env`

```bash
cp .env.example .env
/usr/local/bin/php artisan key:generate
# Deux secrets neufs (à ne pas reprendre du .env local) :
/usr/local/bin/php -r "echo bin2hex(random_bytes(32)), PHP_EOL, bin2hex(random_bytes(32)), PHP_EOL;"
nano .env
```

Valeurs à mettre :

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://meet.zuko.fr
LOG_LEVEL=warning

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=<utilisateur>_zukomeet
DB_USERNAME=<utilisateur>_zukomeet
DB_PASSWORD=<mot de passe de l'étape 4>

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=sync

ZUKO_URL=https://zuko.fr
ZUKOMEET_API_TOKEN=<1er secret>
ZUKOMEET_SHARED_KEY=<2e secret>
ZUKOMEET_MAX_PARTICIPANTS=6

# Relais TURN (étape 13)
ZUKOMEET_TURN_METERED_DOMAIN=zukomeet.metered.live
ZUKOMEET_TURN_METERED_API_KEY=<votre clé>

# Sauvegarde (étape 15)
ZUKOMEET_BACKUP_PATH=/home/<utilisateur>/backups/zukomeet
ZUKOMEET_BACKUP_PG_DUMP=/usr/bin/pg_dump
```

`APP_URL` doit être exact : c'est lui qui fabrique les liens des salles envoyés aux clients.

**Copier `APP_KEY` en lieu sûr** (gestionnaire de mots de passe), hors du serveur : les sauvegardes sont chiffrées avec
elle. Sans elle, aucune sauvegarde ne se relit.

## 9. Base et caches

```bash
/usr/local/bin/php artisan migrate --force
/usr/local/bin/php artisan config:cache
/usr/local/bin/php artisan route:cache
/usr/local/bin/php artisan view:cache
chmod -R u+rwX storage bootstrap/cache
```

### Cron (obligatoire)

cPanel → **Tâches Cron** → « Ajouter une nouvelle tâche Cron » → réglage commun **Une fois par minute** (`* * * * *`),
commande :

```
cd ~/meet.zuko.fr && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Toujours `/usr/local/bin/php`, jamais `php` seul (binaire CGI chez o2switch : la tâche ne ferait rien, sans erreur).
Sans ce cron, ZUKO Meet fonctionne pour les appels, mais :

- ZUKO n'apprend jamais la fin des réunions ni le départ de qui a fermé son onglet ;
- les évènements que ZUKO n'a pas reçus du premier coup ne sont jamais renvoyés ;
- aucune sauvegarde n'est faite ;
- la santé (`/api/v1/health`) passe au rouge au bout de 10 minutes, et ZUKO vous alerte par e-mail.

Vérification :

```bash
cd ~/meet.zuko.fr && /usr/local/bin/php -v && /usr/local/bin/php artisan schedule:list
```

`php -v` doit afficher `(cli)`. La liste doit contenir `zukomeet:battement` et `zukomeet:evenements` (chaque minute),
`zukomeet:fichiers` et `zukomeet:transcriptions` (chaque heure), `zukomeet:sauvegarder` (chaque jour à 03:15, heure de Paris) et `zukomeet:nettoyer`
(chaque jour).

## 10. Premier test, ZUKO Meet seul

```bash
/usr/local/bin/php artisan zukomeet:salle "Test"
```

La commande affiche un lien `https://meet.zuko.fr/abc-defg-hij`. L'ouvrir sur le PC **et** sur le téléphone en 4G
(pas le même wifi) : les deux doivent se voir et s'entendre. Tester aussi le partage d'écran depuis le PC.

Si l'image ne passe pas entre les deux réseaux : il faut un relais TURN (étape 13).

## 11. Brancher ZUKO

Dans le `.env` de ZUKO (`~/zuko.fr/panel-njiezm/.env`), ajouter, avec **exactement les mêmes secrets** qu'à l'étape 8 :

```dotenv
ZUKOMEET_URL=https://meet.zuko.fr
ZUKOMEET_API_TOKEN=<1er secret>
ZUKOMEET_SHARED_KEY=<2e secret>
```

Puis déployer le code de ZUKO qui contient le branchement, et :

```bash
cd ~/zuko.fr/panel-njiezm && /usr/local/bin/php artisan config:cache && /usr/local/bin/php artisan route:cache && /usr/local/bin/php artisan view:cache
```

Ce que ça change dans ZUKO :

- menu **Collaboration → Visio** : ouvre ZUKO Meet déjà connecté (nouvelle réunion, réunions récentes) ;
- type de rendez-vous **Visio sans lien saisi** : une salle est créée pour chaque rendez-vous, son lien part dans l'e-mail
  de confirmation, l'invitation agenda et la page « Gérer mon rendez-vous » du client ;
- bouton **Rejoindre** du jour : l'utilisateur entre en organisateur et fait entrer son client depuis la salle d'attente ;
- un type de rendez-vous qui a déjà un lien (Zoom, Google Meet…) le garde, rien ne change ;
- si ZUKO Meet ne répond pas, la réservation se fait quand même (« le lien vous sera communiqué ») et « Rejoindre »
  recrée la salle le jour venu.

## 12. Test de bout en bout

1. Dans ZUKO : **Collaboration → Visio** → on arrive sur ZUKO Meet, connecté à son nom.
2. Rendez-vous → Réglages → un type « Visio » **sans lien** → ajouter un rendez-vous à la main pour aujourd'hui, avec ton
   adresse e-mail perso comme client.
3. L'e-mail reçu contient `https://meet.zuko.fr/...`.
4. Ouvrir ce lien sur le téléphone (en invité) → salle d'attente.
5. Dans ZUKO, **Rejoindre** sur le rendez-vous → on arrive en organisateur → faire entrer l'invité.
6. **Quitter** côté organisateur : écran de fin avec la durée, les participants et les liens de ZUKO ; côté invité,
   « Merci, la réunion est terminée ».

## 13. Relais TURN avec Metered (recommandé avant d'ouvrir aux clients)

Sans relais, 10 à 15 % des appels peuvent échouer sur les réseaux d'entreprise stricts ou certains réseaux 4G. Metered
(« Open Relay ») offre 20 Go de relais par mois gratuitement, largement assez pour commencer.

1. Ouvrir <https://dashboard.metered.ca/signup> et créer un compte gratuit (adresse e-mail, mot de passe).
2. À la création, Metered demande un **nom d'application** : il donne l'adresse de l'application,
   `<nom>.metered.live`. Pour ZUKO, c'est **`zukomeet.metered.live`** (déjà créé).
3. Dans le tableau de bord : menu **TURN Server**. Si aucun identifiant n'existe, **Add Credential** (nom libre, par
   exemple « meet.zuko.fr »).
4. Sur la ligne de cet identifiant : **Show API Key** → copier la clé affichée.
5. Dans le `.env` de ZUKO Meet :

   ```dotenv
   ZUKOMEET_TURN_METERED_DOMAIN=zukomeet.metered.live
   ZUKOMEET_TURN_METERED_API_KEY=<votre clé>
   ```

6. `/usr/local/bin/php artisan config:cache`.

Fonctionnement : le serveur demande la liste des relais à Metered
(`https://zukomeet.metered.live/api/v1/turn/credentials?apiKey=…`), la garde 4 heures (`ZUKOMEET_TURN_METERED_CACHE_HOURS`)
et la donne aux navigateurs. Si Metered ne répond pas, ZUKO Meet utilise le relais fixe (`ZUKOMEET_TURN_URLS`, s'il est
renseigné) puis la connexion directe seule, sans jamais afficher d'erreur ; l'incident est noté dans
`storage/logs/laravel.log` et un nouvel essai a lieu 5 minutes plus tard.

Vérification :

- la santé (étape 16) affiche `"turn": "metered"` ;
- ouvrir `https://meet.zuko.fr/test` : la ligne « Relais disponible » doit être verte.

Relais fixe (autre fournisseur, coturn) : `ZUKOMEET_TURN_URLS`, `ZUKOMEET_TURN_USERNAME`, `ZUKOMEET_TURN_CREDENTIAL`.
Metered, s'il est renseigné, passe avant.

## 14. Page « Tester mon matériel »

`https://meet.zuko.fr/test` vérifie la caméra, le micro (barre qui bouge), le haut-parleur (son de test) et la connexion
(relais disponible ou non). Elle est proposée sur l'accueil et sous le bouton « Participer ». À envoyer à un client qui
n'arrive pas à se connecter.

## 15. Sauvegarde quotidienne

Chaque jour à 03:15 (heure de Paris), `zukomeet:sauvegarder` fait une copie de la base : `pg_dump` → compressée →
chiffrée avec `APP_KEY`, dans `ZUKOMEET_BACKUP_PATH`, gardée 14 jours (`ZUKOMEET_BACKUP_KEEP_DAYS`). Mot de passe de
la base jamais en ligne de commande, dossier en 700, fichiers en 600, refus d'un dossier accessible depuis le web.

```bash
which pg_dump && pg_dump --version     # mettre ce chemin dans ZUKOMEET_BACKUP_PG_DUMP (souvent /usr/bin/pg_dump)
mkdir -p ~/backups/zukomeet && chmod 700 ~/backups/zukomeet
cd ~/meet.zuko.fr && /usr/local/bin/php artisan config:cache
/usr/local/bin/php artisan zukomeet:sauvegarder      # première sauvegarde, à la main
ls -lh ~/backups/zukomeet                            # zukomeet-AAAA-MM-JJ-HHMMSS.dump.gz.enc et .json
```

Relire une sauvegarde (toujours d'abord dans une base vide, jamais directement en production) :

```bash
/usr/local/bin/php artisan zukomeet:restaurer                     # la plus récente ; ou : zukomeet:restaurer <fichier>
# → écrit un fichier .dump vérifié (empreinte du manifeste) à côté de la sauvegarde
pg_restore --list ~/backups/zukomeet/zukomeet-….dump | head
PGPASSWORD='…' pg_restore --host=localhost --username=<utilisateur> --dbname=<base_vide> \
  --no-owner --no-privileges --exit-on-error ~/backups/zukomeet/zukomeet-….dump
rm ~/backups/zukomeet/zukomeet-….dump                              # le fichier en clair, une fois fini
```

« Déchiffrement impossible » : la sauvegarde a été faite avec une autre `APP_KEY`. Reprendre la clé copiée en lieu sûr.

## 16. Vérifier la santé

```bash
curl -s -H "Authorization: Bearer <1er secret>" https://meet.zuko.fr/api/v1/health
```

Réponse attendue une fois le cron en route et la première sauvegarde faite :

```json
{"ok": true, "app": "zukomeet", "db": true, "scheduler_last_run_at": "…", "backup_last_at": "…",
 "backup_age_hours": 0.2, "turn": "metered", "outbox_pending": 0, "rooms_active": 0, …}
```

`ok` vaut `false` si la base ne répond pas, si le cron n'est pas passé depuis 10 minutes, ou s'il n'y a pas de
sauvegarde de moins de 36 heures. ZUKO interroge cette adresse et prévient par e-mail après 3 échecs.
`outbox_pending` : évènements que ZUKO n'a pas encore reçus (renvoyés chaque minute, 10 essais).

## 17. Fichiers partagés pendant la réunion

Les participants entrés dans une réunion peuvent s'envoyer des fichiers (bouton trombone). Ils sont rangés hors du web,
dans `storage/app/private/meet-files`, téléchargés seulement par les participants de la réunion, et **effacés à la fin
de la réunion**, au plus tard après 24 heures (`zukomeet:fichiers`, chaque heure, par le cron). Programmes, scripts,
pages web et documents à macros sont refusés (nom et contenu).

Réglages (`.env`, valeurs par défaut) :

```dotenv
ZUKOMEET_FILES_ENABLED=true        # false : plus de bouton, envois refusés
ZUKOMEET_FILES_MAX_MB=20           # par fichier
ZUKOMEET_FILES_ROOM_MAX_MB=100     # par réunion
ZUKOMEET_FILES_TOTAL_MAX_MB=1024   # pour tout ZUKO Meet (hébergement mutualisé)
ZUKOMEET_FILES_KEEP_HOURS=24       # au plus tard
ZUKOMEET_FILES_MIN_FREE_MB=500     # envoi refusé s'il reste moins d'espace disque
```

PHP doit accepter des envois au moins aussi lourds : cPanel → **Sélectionner une version de PHP** → **Options** →
`upload_max_filesize` = `25M` (ou plus) et `post_max_size` = `30M` (ou plus). Vérifier :

```bash
/usr/local/bin/php -i | grep -E "upload_max_filesize|post_max_size"     # pour la ligne de commande
```

Les pages web utilisent les réglages de cPanel (pas forcément ceux de la ligne de commande) : faire un essai avec un
fichier de 15 Mo dans une réunion. Si l'envoi échoue avec « Fichier trop lourd ou envoi interrompu », c'est cette limite.

## 18. Sous-titres et compte rendu

Rien à installer : la reconnaissance vocale est faite par le navigateur de chaque participant (Chrome, Edge ; Firefox
et Safari n'affichent alors qu'un message « Sous-titres indisponibles dans ce navigateur »). L'organisateur l'active
dans « Réglages » ; chaque personne accepte ou refuse pour elle-même. Pour une salle liée à ZUKO, le texte est envoyé à
ZUKO à la fin de la réunion (`transcript.saved`), puis effacé de ZUKO Meet. `zukomeet:transcriptions` (chaque heure,
par le cron) efface tout ce qui aurait plus de 7 jours.

## 19. Liens proposés par ZUKO pendant l'appel

Rien à régler : la route `POST /api/v1/rooms/{external_ref}/actions` utilise le jeton `ZUKOMEET_API_TOKEN` et
n'accepte que des liens https sur le domaine de `ZUKO_URL`. Vérifiez donc que `ZUKO_URL` est exactement l'adresse
publique de ZUKO (ex. `https://zuko.fr`, sans `www` si ZUKO n'en utilise pas) : un lien sur un autre hôte est refusé (422).

## Mettre à jour plus tard

```bash
cd ~/meet.zuko.fr && git pull && /usr/local/bin/php $(which composer) install --no-dev --optimize-autoloader \
  && /usr/local/bin/php artisan migrate --force && /usr/local/bin/php artisan config:cache \
  && /usr/local/bin/php artisan route:cache && /usr/local/bin/php artisan view:cache
```

## En cas de problème

| Symptôme | Cause probable |
|---|---|
| Caméra refusée, aucune demande d'autorisation | Pas en https (étape 2) |
| Erreur 500 | `storage/logs/laravel.log` ; souvent `.env` (base) ou droits sur `storage` |
| « Ce lien de connexion a expiré » depuis ZUKO | `ZUKOMEET_SHARED_KEY` différente entre les deux `.env`, ou `config:cache` oublié d'un côté, ou horloge |
| Les rendez-vous Visio n'ont pas de lien | `ZUKOMEET_API_TOKEN` différent, ou ZUKO n'arrive pas à joindre meet.zuko.fr : `storage/logs` de ZUKO (« ZUKO → ZUKO Meet ») |
| Les participants se voient en wifi mais pas en 4G | Relais TURN manquant (étape 13) ; `/test` le dit (« Relais disponible ») |
| Santé : `"turn": "static"` ou `"none"` alors que Metered est renseigné | Clé ou domaine faux, ou Metered injoignable : `storage/logs/laravel.log` (« Metered ») ; `config:cache` oublié |
| Santé : `scheduler_last_run_at` vide ou ancien | Cron absent, ou `php` au lieu de `/usr/local/bin/php` (étape 9, « Cron ») |
| Santé : `backup_last_at` vide | Première sauvegarde pas encore faite, ou en échec : lancer `zukomeet:sauvegarder` à la main et lire le message |
| ZUKO ne voit pas la fin des réunions | Cron absent ; ou `outbox_pending` élevé : ZUKO injoignable ou jeton différent (`storage/logs/laravel.log`, « ZUKO Meet → ZUKO ») |
| Requêtes `/api/salle/.../sync` refusées (403, 429) | Pare-feu applicatif d'o2switch : demander au support d'autoriser ces requêtes fréquentes pour meet.zuko.fr |
