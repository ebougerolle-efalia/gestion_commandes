# Gestion des Commandes

Application de gestion des commandes pour les **traiteurs et commerces de bouche** : saisie en boutique, production au laboratoire, retraits, statistiques.

Une instance par client, avec une ou plusieurs boutiques. Le nom, le logo et les coordonnées de chaque client se règlent dans **Paramètres** et sont repris dans l'application et sur les éditions.

- **Dépôt** : https://github.com/ebougerolle-efalia/gestion_commandes
- **Branche par défaut** : `develop` (intégration) — `master` = production

## Branches et instances

| Instance | URL | Branche suivie | Mise à jour | Données |
|----------|-----|----------------|-------------|---------|
| **Production** | https://gestion-commandes.bougerolle.ovh | `master` | automatique (webhook) | réelles |
| **Intégration** | https://integration-commandes.bougerolle.ovh | `develop` | automatique (webhook) | fictives |
| **Démo** | https://demo-commandes.bougerolle.ovh | `DEPLOY_BRANCH` de son `.env.local` | manuelle (`./deploy.sh`) | fictives |

Circuit d'une modification :

```
branche de travail ──PR──▶ develop ──▶ intégration mise à jour : on teste
                                 │
                                 └──PR develop → master──▶ production mise à jour
```

1. Créer une branche depuis `develop`, ouvrir une PR **vers `develop`** (cible par défaut).
2. Une fois fusionnée, l'intégration se redéploie seule : faire tester.
3. Quand c'est validé, ouvrir une PR **`develop` → `master`** : la production se redéploie seule.

Ne jamais pousser directement sur `master`.

## Technologies

- **Backend** : PHP 8.1+ / Symfony 7 / Doctrine ORM
- **Base de données** : SQLite
- **Frontend** : Twig + Tailwind CSS v4 (CDN) + JavaScript vanilla
- **Design** : inspiré TailAdmin — sidebar sombre, cards arrondies, DataTables
- **Icônes** : Font Awesome 6 · **Police** : Inter (Google Fonts)
- **Pas de dépendance npm** — tout vient de CDN

## Installation locale (développement)

```bash
git clone https://github.com/ebougerolle-efalia/gestion_commandes.git
cd gestion_commandes

composer install

php bin/console doctrine:schema:create

php -S localhost:8080 -t public/
```

L'application est accessible sur `http://localhost:8080`.

## Première utilisation

1. Aller sur **Cartes** → Créer une carte (ex: "NOEL-2026")
2. Ou importer un backup JSON existant via **Sauvegarde** → Restaurer

Les backups JSON sont **compatibles** avec l'ancienne version Node.js (format v2.0).

## Structure du projet

```
gestion_commandes/
├── bin/console                 # Console Symfony
├── deploy.sh                   # Script de déploiement (install + update)
├── setup-server.sh             # Configuration serveur Debian/Ubuntu + HTTPS
├── .env                        # Variables par défaut
├── .env.local.example          # Modèle pour la production
├── config/
│   ├── bundles.php
│   ├── routes.yaml
│   ├── services.yaml
│   └── packages/
│       ├── doctrine.yaml       # Config SQLite + ORM
│       ├── framework.yaml
│       └── twig.yaml
├── public/
│   ├── index.php               # Point d'entrée
│   ├── webhook.php             # Webhook GitHub (déploiement auto)
│   └── css/app.css             # Surcharges CSS (print)
├── src/
│   ├── Kernel.php
│   ├── Controller/
│   │   ├── CommandeController.php    # CRUD commandes + impression + production + poids
│   │   ├── ProduitController.php     # CRUD produits + API autocomplétion
│   │   ├── CategorieController.php   # CRUD catégories + drag & drop
│   │   ├── CarteController.php       # Gestion cartes + duplication + renommage
│   │   ├── StatistiqueController.php # KPI + décompte + stats par date
│   │   └── BackupController.php      # Export/import JSON
│   ├── Entity/
│   │   ├── Carte.php
│   │   ├── Categorie.php
│   │   ├── Produit.php
│   │   ├── Commande.php
│   │   └── LigneCommande.php
│   ├── Repository/
│   │   ├── CarteRepository.php
│   │   ├── CategorieRepository.php
│   │   ├── ProduitRepository.php     # Recherche autocomplétion
│   │   ├── CommandeRepository.php    # Stats + numérotation + devis
│   │   └── LigneCommandeRepository.php
│   └── Service/
│       ├── BackupService.php         # Export/import SQL direct
│       └── CarteService.php          # Duplication de carte
├── templates/
│   ├── base.html.twig                # Layout TailAdmin (sidebar + header + scroll)
│   ├── carte/index.html.twig
│   ├── commande/
│   │   ├── index.html.twig           # Liste DataTable (pagination, recherche, per-page)
│   │   ├── form.html.twig            # Saisie commande (autocomplétion, panier, poids)
│   │   ├── print.html.twig           # Fiche client imprimable A4
│   │   └── etiquettes.html.twig      # Étiquettes 105×37mm avec calibration
│   ├── produit/index.html.twig       # Catalogue DataTable
│   ├── categorie/index.html.twig     # Catégories drag & drop
│   ├── statistique/index.html.twig   # KPI + décompte + indicateurs
│   └── backup/index.html.twig        # Sauvegarde / restauration
├── var/data/                          # Base SQLite (créée automatiquement)
└── composer.json
```

## Fonctionnalités

### Interface
- Design moderne inspiré **TailAdmin** — sidebar sombre (#1c2434), cards blanches arrondies
- Responsive : sidebar escamotable sur mobile
- Header fixe, contenu scrollable indépendamment

### Production et retraits
- **Menus** : un produit peut contenir d'autres plats de la carte (page Produits) ; la production compte et marque « Fait » chaque plat, additionné aux ventes à la carte, et chaque plat a son étiquette. Plats **au choix** (ex. « Dessert au choix ») : la répartition se saisit dans la commande, et la production affiche « à choisir » tant qu'elle est incomplète. Le prix et les statistiques de vente restent ceux du menu
- **Production** : par produit, « Tout marquer fait » en une fois, ou commande par commande, fiche labo PDF sans montants
- **Retraits** : une fiche par commande (retraits du jour par défaut), produits à cocher un par un avant de valider
- **Affluence** : retraits prévus par plage horaire (heure creuse à conseiller) et retraits effectués, à l'échelle de 15 min à un jour

### Commandes
- **DataTable** : pagination, sélecteur par page (5/10/15/25/50), recherche temps réel
- **Lignes dépliables** : détail produits, quantités, prix, montants
- Autocomplétion produits, numérotation automatique, devis conformes (D-AAAA-XXXX)
- Acomptes, reste à payer, date/créneau de retrait, commentaires
- **Suivi de production** : boutons cliquables AJAX, compteur dans la ligne principale
- **Produits à peser** : saisie du poids en kg (formulaire ou détail commande), calcul = poids × prix/kg

### Clients
- Fichier clients commun à toutes les cartes : nom, téléphone, email, note (allergies, habitudes)
- Saisie d'une commande : recherche d'un client existant par nom ou téléphone, ou nouveau client créé à l'enregistrement (même nom et même téléphone = même fiche)
- Fiche client : coordonnées, historique des commandes, « Nouvelle commande » préremplie ; fusion des doublons et suppression (admin)
- Les commandes gardent leur copie du nom et du téléphone ; `app:clients:rattacher` (lancé à chaque déploiement) crée les fiches des commandes qui n'en ont pas

### Impression
- **Fiche client** A4 complète
- **Étiquettes** 105×37mm, grille CSS 2×8 = 16/page, calibration imprimante (offset X/Y sauvegardé)

### Produits & Catégories
- DataTable avec pagination/recherche, CRUD via modales
- Produits à peser (prix/kg), unités multiples, activation/désactivation
- Catégories réordonnables par drag & drop

### Cartes (multi-événements)
- Duplication avec catégories/produits, renommage, suppression protégée

### Statistiques
- KPI, panier moyen, taux d'acompte, répartition par date, lieu et catégorie, quantités par produit (PDF, Excel), comparaison entre cartes

### Boutiques et paramètres
- **Paramètres** (admin) : nom affiché, activité, logo, adresse, contact, raison sociale, SIRET, TVA, NAF, pied des éditions — repris dans l'application et sur tous les PDF
- **Boutiques** : chaque commande appartient à une boutique ; une boutique peut avoir sa propre adresse (reprise sur ses fiches)
- Cartes **communes, activables par boutique** ; lieux de retrait communs ou propres à une boutique
- Utilisateurs **rattachés à des boutiques** : un vendeur ne voit que ses boutiques, l'administrateur toutes (sélecteur en haut de l'écran)
- Avec une seule boutique, l'interface reste celle d'origine ; `app:boutiques:initialiser` (lancé à chaque déploiement) crée la boutique principale et y rattache les commandes sans boutique

### Sauvegarde
- Export/import JSON complet (boutiques et paramètres inclus), compatible ancienne version Node.js (v2.0)

## API internes (AJAX)

| Route | Méthode | Description |
|-------|---------|-------------|
| `/api/produits/recherche?q=...&carteId=...` | GET | Autocomplétion produits |
| `/api/production/{ligneId}` | POST | Toggle production (fait/pas fait) |
| `/api/lignes/production` | POST | Marquer plusieurs lignes fait / à faire (page Production) |
| `/api/commandes/{id}/retrait` | POST | Valider / annuler le retrait d'une commande entière (la solde) |
| `/api/ligne/{ligneId}/poids` | POST | Mise à jour poids produit à peser |
| `/api/commandes/{carteId}/devis/{id}` | POST | Générer numéro de devis |

## Déploiement

### Fichiers de déploiement

| Fichier | Rôle |
|---------|------|
| `deploy.sh` | Installation ET mises à jour depuis GitHub (branche `DEPLOY_BRANCH` de `.env.local`, `master` par défaut) |
| `setup-server.sh` | Config initiale serveur Debian/Ubuntu + Nginx + HTTPS |
| `public/webhook.php` | Webhook GitHub — déploiement auto à chaque push sur la branche suivie |
| `.env.local.example` | Modèle de configuration production |

### 1. Premier déploiement sur le serveur

```bash
ssh user@serveur

# Cloner le dépôt
sudo git clone https://github.com/ebougerolle-efalia/gestion_commandes.git /var/www/gestion_commandes
cd /var/www/gestion_commandes

# Configuration automatique (Debian/Ubuntu)
# Installe PHP, Nginx, Composer, HTTPS via Certbot, lance le déploiement
sudo ./setup-server.sh
```

Le script `setup-server.sh` fait tout automatiquement :
1. Installe PHP 8.3 + FPM + SQLite + Nginx + Composer + Certbot
2. Clone le repo, crée le `.env.local` avec un `APP_SECRET` aléatoire
3. Lance `deploy.sh` (composer install, schema create, cache clear)
4. Configure Nginx avec le vhost pour `gestion-commandes.bougerolle.ovh`
5. Installe le certificat SSL via Certbot (HTTPS obligatoire, redirect HTTP→HTTPS)
6. Configure le sudoers pour le webhook

Après exécution, l'application est accessible sur **https://gestion-commandes.bougerolle.ovh**.

#### Configuration manuelle (si besoin)

```bash
cp .env.local.example .env.local
nano .env.local   # Adapter APP_SECRET et WEBHOOK_SECRET

chmod +x deploy.sh
./deploy.sh
```

### 2. Mise à jour

```bash
cd /var/www/gestion_commandes
./deploy.sh
```

Le script `deploy.sh` fait automatiquement :
1. Sauvegarde la base SQLite (garde les 10 dernières dans `var/backups/` ; les sauvegardes manuelles `bougerolle-avant-*.db` ne sont pas supprimées) et programme la sauvegarde quotidienne (`backup.sh`, 2h30, 30 jours conservés dans `var/backups/quotidien/`, journal dans `var/log/backup.log`)
2. `git pull` de la branche suivie (`DEPLOY_BRANCH`, sinon `master`)
3. `composer install` (optimisé, sans dev)
4. Migrations du schéma si nécessaire
5. Cache clear + warmup
6. Permissions sur `var/`

### 3. Déploiement automatique (webhook GitHub)

Chaque instance a **son propre webhook**, qui ne redéploie que sur un push de la branche qu'elle suit (les autres pushs sont ignorés).

**Sur GitHub** → Settings → Webhooks → Add webhook :
- Payload URL : `https://<domaine-de-l-instance>/webhook.php`
- Content type : `application/json`
- Secret : le même que `WEBHOOK_SECRET` dans le `.env.local` de l'instance
- Events : ☑ Just the push event

Les logs du webhook sont dans `var/log/webhook.log` de chaque instance.

### 4. Workflow quotidien

```bash
git switch develop && git pull
git switch -c ma-modification
# … modifications …
git add <fichiers modifiés>        # jamais git add -A (dépôt public : pas de base ni d'export)
git commit -m "Description"
git push -u origin ma-modification
gh pr create                       # vers develop par défaut

# PR fusionnée → intégration à jour, on teste
# Validé → gh pr create --base master --head develop, puis fusion → production à jour
```

À chaque déploiement, la base SQLite est sauvegardée et le cache vidé.

### 5. Créer une nouvelle instance (intégration, démo, client…)

Sur le serveur, chaque instance a son dossier `/srv/<nom>`. `deploy.sh` en déduit le nom de sa sauvegarde quotidienne (`/etc/cron.d/<nom>-backup`), sans toucher aux autres instances.

```bash
git clone -b develop https://github.com/ebougerolle-efalia/gestion_commandes.git /srv/<nom>
cd /srv/<nom>
cp .env.local.example .env.local   # APP_SECRET et WEBHOOK_SECRET aléatoires (openssl rand -hex 32)
echo "DEPLOY_BRANCH=develop" >> .env.local
chown root:www-data .env.local && chmod 640 .env.local
./deploy.sh

# Données fictives (refusé si la base contient déjà des commandes — jamais sur la production)
sudo -u www-data php bin/console app:demo:initialiser <carte.json> <mot-de-passe>
```

Puis : vhost Nginx (modèle ci-dessous, `root /srv/<nom>/public`), `certbot --nginx -d <domaine> --redirect`, sudoers `/etc/sudoers.d/<nom>` (`www-data ALL=(root) NOPASSWD: /srv/<nom>/deploy.sh ""`) et webhook GitHub pointant sur `https://<domaine>/webhook.php`.

### Configuration Nginx (référence)

Le vhost est créé automatiquement par `setup-server.sh`. Configuration générée :

```nginx
server {
    listen 80;
    server_name gestion-commandes.bougerolle.ovh;
    return 301 https://$host$request_uri;  # Redirect HTTP → HTTPS
}

server {
    listen 443 ssl;
    server_name gestion-commandes.bougerolle.ovh;
    root /var/www/gestion_commandes/public;
    index index.php;

    # SSL géré par Certbot
    ssl_certificate /etc/letsencrypt/live/gestion-commandes.bougerolle.ovh/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/gestion-commandes.bougerolle.ovh/privkey.pem;

    client_max_body_size 20M;

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location ~ ^/index\.php(/|$) {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        internal;
    }

    location ~ /\. { deny all; }
    location ~ /(var|config|src|vendor|bin|templates)/ { deny all; }
}
```

### Serveur PHP intégré (réseau local / dev)

```bash
php -S 0.0.0.0:8080 -t public/
```

Accessible depuis tablette/autre PC via `http://<ip-du-pc>:8080`.

## Notes techniques

- **Cache Twig** : vider avec `php bin/console cache:clear` ou supprimer `var/cache/`
- **SQLite** : fichier unique `var/data/bougerolle.db`
- **Tailwind CSS v4** via CDN `@tailwindcss/browser@4` — pas de build nécessaire
- **Pas de jQuery** — JavaScript vanilla ES6+
- **Étiquettes** : paramétrer l'impression en "Taille réelle / 100%" et marges "Aucune"
- **HTTPS** : certificat Let's Encrypt renouvelé automatiquement par Certbot

## Licence

Logiciel privé — tous droits réservés.
