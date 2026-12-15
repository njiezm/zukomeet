# Mettre ZUKO Meet en ligne sur o2switch (meet.zuko.fr)

ZUKO est déjà sur ce compte o2switch (`~/zuko.fr/panel-njiezm`). ZUKO Meet s'installe à côté, sur le même compte,
dans son propre dossier et avec sa propre base. Compter une heure, propagation du certificat comprise.

Ordre : sous-domaine → https → base PostgreSQL → code → `.env` → migrations → test seul → branchement ZUKO → test de bout en bout.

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
```

`APP_URL` doit être exact : c'est lui qui fabrique les liens des salles envoyés aux clients.

## 9. Base et caches

```bash
/usr/local/bin/php artisan migrate --force
/usr/local/bin/php artisan config:cache
/usr/local/bin/php artisan route:cache
/usr/local/bin/php artisan view:cache
chmod -R u+rwX storage bootstrap/cache
```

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

## 13. Relais TURN (recommandé avant d'ouvrir aux clients)

Sans relais, 10 à 15 % des appels peuvent échouer sur les réseaux d'entreprise stricts. Pour commencer, un relais gratuit :
créer un compte sur Open Relay (Metered), récupérer les adresses et identifiants, puis dans le `.env` de ZUKO Meet :

```dotenv
ZUKOMEET_TURN_URLS=turn:<serveur>:80,turn:<serveur>:443,turns:<serveur>:443?transport=tcp
ZUKOMEET_TURN_USERNAME=<identifiant>
ZUKOMEET_TURN_CREDENTIAL=<mot de passe>
```

et relancer `/usr/local/bin/php artisan config:cache`.

## 14. Cron (facultatif)

cPanel → **Tâches Cron** :

```
* * * * * cd ~/meet.zuko.fr && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Il lance `zukomeet:nettoyer` une fois par jour (salles inactives depuis 30 jours). Sans lui, les vieux messages de mise
en relation sont quand même effacés au fil de l'eau.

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
| Les participants se voient en wifi mais pas en 4G | Relais TURN manquant (étape 13) |
| Requêtes `/api/salle/.../sync` refusées (403, 429) | Pare-feu applicatif d'o2switch : demander au support d'autoriser ces requêtes fréquentes pour meet.zuko.fr |
