# Vision Power Board

Un forum francophone en PHP, avec MySQL comme configuration par défaut et des profils MariaDB, PostgreSQL et MongoDB. Son thème bleu original s’inspire d’Invision Power Board 2.0. Les rubriques, les enveloppes de lecture et les pages de discussion reprennent la présentation des forums du début des années 2000.

## Découvrir le forum

Ouvrez **APERCU.html** par double-clic dans Edge, Chrome ou Firefox. L’index, la recherche, les profils et les discussions fonctionnent hors ligne. Pour essayer une publication, cliquez sur **Connexion**, choisissez un pseudo temporaire et entrez dans une rubrique. Les essais sont conservés dans l’onglet si le navigateur autorise le stockage de session. Ils sont indépendants de la base utilisée par le forum installé.

Cliquez sur **Essayer l’administration** dans la barre de connexion pour ouvrir le tableau de bord de démonstration. Un signalement d’exemple permet d’essayer son traitement et d’en retrouver la trace dans le journal. Ce raccourci appartient uniquement au fichier d’aperçu.

## Mettre à jour un forum Vision Power Board déjà installé

1. Sauvegardez la base et la configuration en cours.
2. Sur un hébergement, mettez à jour les dossiers `app/`, `public/`, `data/`, `bin/` et `plugins/`. Conservez votre `config/config.php`.
3. Avec Docker, copiez les fichiers mis à jour dans le même dossier de projet, gardez votre `.env` et le volume de la base choisie, puis reconstruisez le service du forum avec le même fichier Compose.
4. Ouvrez le forum. La première requête ajoute les tables manquantes et les index de recherche au contenu existant. Accordez au compte SQL les droits CREATE, REFERENCES, ALTER et INDEX sur la base du forum, en plus de SELECT, INSERT, UPDATE et DELETE. Sur une grosse installation, prévoyez du temps pour l’indexation des messages. L’administrateur existant accède au panneau via **Administration**.

## Administration et modération

Sur ordinateur, le menu de gauche regroupe les commandes par fonction et la page sélectionnée s’ouvre à droite. Cliquez sur l’intitulé d’un groupe pour le replier ou le déplier. Sur téléphone, **Menu du panneau** ouvre la même navigation.

| Section du panneau | Opérations |
| --- | --- |
| Tableau de bord | Consulter les effectifs du forum et le nombre de signalements ouverts |
| Forums et catégories | Créer une rubrique dans une catégorie existante ou nouvelle, modifier les noms, l’ordre, la description et le rattachement |
| Membres et groupes | Filtrer par pseudo, attribuer le groupe Membre, Modérateur ou Lecture seule |
| Signalements | Lire le motif, ouvrir le message concerné, classer le dossier et consulter les dossiers traités |
| Journal des actions | Retrouver les modifications administratives avec leur auteur et leur date |

L’administrateur gère toutes les sections. Les modérateurs accèdent au tableau de bord et aux signalements. Depuis un sujet, modérateurs et administrateurs peuvent l’épingler, le déplacer, le fermer ou le rouvrir. Le groupe Lecture seule permet de consulter et de suivre les sujets, tout en suspendant la publication et le vote. Le compte administrateur reste protégé dans l’écran de gestion des groupes.

## Installer sur Windows avec Docker Desktop

1. Démarrez Docker Desktop en mode conteneurs Linux. Décompressez l’archive et ouvrez un terminal PowerShell dans le dossier contenant `compose.yaml`.
2. Créez le fichier de configuration avec `Copy-Item .env.example .env`. Dans `.env`, donnez trois valeurs privées et différentes à `MYSQL_PASSWORD`, `MYSQL_ROOT_PASSWORD` et `INSTALL_KEY`. Utilisez par exemple trois chaînes aléatoires de 24 caractères alphanumériques. Gardez ce fichier privé.
3. Lancez `docker compose up -d --build`. Le premier démarrage télécharge les images PHP et MySQL. Les données sont conservées dans le volume `forum_data`.
4. Ouvrez **http://localhost:8080/**. Saisissez votre clé d’installation, un pseudo administrateur et un mot de passe d’au moins 10 caractères. Laissez **Ajouter les discussions et les membres d’exemple** coché pour retrouver le contenu de l’aperçu. Décochez cette option pour démarrer avec sept rubriques vides.
5. Cliquez sur **Installer le forum**. Vous êtes connecté avec votre compte administrateur. Ouvrez **Administration** pour ajouter une rubrique ou une catégorie. Dans un sujet, les boutons de modération permettent de l’épingler, de le fermer et de le rouvrir.

Pour arrêter le forum, utilisez `docker compose stop`. Pour le relancer, utilisez `docker compose up -d`. La configuration fournie écoute uniquement sur votre ordinateur. Si le port 8080 est occupé, changez `FORUM_PORT` dans `.env`, relancez Compose et ouvrez le nouveau port. Gardez les mêmes identifiants de base de données entre les redémarrages.

Les fichiers Compose disponibles sont `compose.yaml` pour MySQL, `compose.mariadb.yaml` pour MariaDB, `compose.postgresql.yaml` pour PostgreSQL et `compose.mongodb.yaml` pour MongoDB. Pour les trois derniers, renseignez dans `.env` `DB_NAME`, `DB_USER`, `DB_PASSWORD` et `DB_ADMIN_PASSWORD`, puis démarrez le bon profil, par exemple `docker compose -f compose.postgresql.yaml up -d --build`.

### Utiliser MongoDB

Le forum complet fonctionne sur MongoDB : installation, lecture, publication, recherche, modération, messagerie privée, administration et sauvegarde.

1. Dans `.env`, renseignez `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_ADMIN_PASSWORD` et `INSTALL_KEY`. Laissez `RB_MONGODB_URI` vide ou absent : Docker relie lui-même le forum au conteneur MongoDB.
2. Lancez `docker compose -f compose.mongodb.yaml up -d --build`. Le premier démarrage télécharge l’image `mongo:8.0`, crée un jeu de réplicas à un seul nœud (indispensable aux transactions) et le compte du forum, limité à sa propre base. Les données sont conservées dans le volume `forum_mongodb_data`.
3. Ouvrez **http://localhost:8080/** et terminez l’installation comme pour MySQL.

Pour les commandes suivantes, ajoutez toujours `-f compose.mongodb.yaml`, par exemple `docker compose -f compose.mongodb.yaml exec forum php /var/www/bin/diagnostic.php`.

**Sauvegarde.** Sous MongoDB, **Administration › Données › Exporter en JSON (ZIP)** télécharge une archive qui contient un fichier JSON par collection et un fichier `manifest.json`. Pour la restaurer, copiez-la dans le conteneur puis lancez la commande de restauration. L’option `--replace` remplace un forum déjà présent ; sans elle, la base doit être vide.

```powershell
docker compose -f compose.mongodb.yaml cp .\vision-power-board.zip forum:/tmp/sauvegarde.zip
```

```powershell
docker compose -f compose.mongodb.yaml exec forum php /var/www/bin/restore.php /tmp/sauvegarde.zip --replace
```

**Passer d’un forum SQL à MongoDB.** `bin/sql-to-mongo.php` copie un forum MySQL, MariaDB ou PostgreSQL en gardant tous les identifiants, les comptes et leurs mots de passe, les messages, les pièces jointes et les réglages. Le forum SQL n’est pas modifié.

1. Exportez le forum SQL, puis récupérez l’archive sur votre ordinateur (ajoutez `-f compose.postgresql.yaml` ou `-f compose.mariadb.yaml` si besoin) :

   ```powershell
   docker compose exec forum php /var/www/bin/sql-to-mongo.php /tmp/forum.zip
   ```

   ```powershell
   docker compose cp forum:/tmp/forum.zip .\forum-sql.zip
   ```

2. Arrêtez le forum SQL (`docker compose stop`), démarrez le profil MongoDB **sans l’installer**, puis restaurez l’archive dans sa base encore vide :

   ```powershell
   docker compose -f compose.mongodb.yaml up -d --build
   ```

   ```powershell
   docker compose -f compose.mongodb.yaml cp .\forum-sql.zip forum:/tmp/forum.zip
   ```

   ```powershell
   docker compose -f compose.mongodb.yaml exec forum php /var/www/bin/restore.php /tmp/forum.zip
   ```

3. Ouvrez le forum et connectez-vous avec vos identifiants habituels. Les deux installations utilisent des volumes distincts : le forum SQL reste disponible tant que vous ne supprimez pas son volume.

Hors Docker, la commande accepte aussi `--mongodb-uri=mongodb://compte:motdepasse@hote:27017/base` pour écrire l’archive puis la restaurer aussitôt dans cette base.

## Installer avec PHP et une base SQL sur un hébergement

Prévoyez PHP **8.1 ou ultérieur**, PDO et le pilote correspondant : **pdo_mysql** pour MySQL ou MariaDB, **pdo_pgsql** pour PostgreSQL. Il faut aussi l’extension **zip** pour les sauvegardes compressées et les sessions PHP. Le navigateur doit autoriser JavaScript et les cookies. Le parcours SQL de l’application n’utilise pas Composer. Pour MongoDB (version 5.0 ou ultérieure, en jeu de réplicas), ajoutez l’extension PHP `mongodb` et lancez `composer install` pour la bibliothèque déclarée dans `composer.json` ; l’image Docker fait les deux. Choisissez alors `mongodb` dans `driver` et laissez `mongodb_uri` vide, ou renseignez-y l’adresse complète du serveur.

1. Créez une base vide avec le jeu de caractères adapté au moteur (`utf8mb4` pour MySQL/MariaDB, UTF8 pour PostgreSQL). Accordez au compte dédié les droits SELECT, INSERT, UPDATE, DELETE, CREATE, REFERENCES, ALTER et INDEX sur cette base.
2. Placez `app/`, `data/`, `config/`, `bin/`, `plugins/` et `public/` sur votre hébergement, au même niveau. Faites pointer la racine du site sur **public/**. Sur un hébergement à répertoire web imposé, placez le contenu de `public/`, y compris `.htaccess`, dans le répertoire web et les autres dossiers dans son répertoire parent.
3. Copiez `config/config.example.php` vers `config/config.php`. Choisissez `mysql`, `mariadb` ou `pgsql` dans `driver`, puis renseignez l’hôte, le port, la base, le compte, son mot de passe et une clé d’installation privée d’au moins 16 caractères. Le fuseau initial est **Europe/Brussels** et peut être modifié dans ce fichier.
4. Ouvrez l’adresse du site en HTTPS et terminez l’assistant. Le compte créé devient administrateur. Une fois l’installation terminée, les inscriptions normales créent des comptes membres. Les comptes d’exemple sont réservés au contenu de démonstration.

Pour un essai local sans Docker, une fois la base et la configuration en place, lancez depuis le dossier du projet :

```powershell
php -S 127.0.0.1:8080 -t public
```

Le serveur intégré de PHP convient au développement local. Pour un hébergement public, servez le dossier public avec Apache ou Nginx et PHP, avec HTTPS.

## Mettre le forum en ligne derrière un serveur intermédiaire

Avec Docker, le forum n’écoute que sur `127.0.0.1` : un serveur intermédiaire (Nginx, Caddy, Traefik…) reçoit les visiteurs en HTTPS et leur transmet les pages. Le forum voit alors l’adresse IP de cet intermédiaire, et non celle des visiteurs. Pour que les limites de tentatives de connexion, le blocage d’adresses IP et le cookie de session sécurisé fonctionnent :

1. Configurez l’intermédiaire pour transmettre `X-Forwarded-For` (adresse du visiteur) et `X-Forwarded-Proto` (`https`). Avec Nginx : `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;` et `proxy_set_header X-Forwarded-Proto $scheme;`. Caddy et Traefik le font par défaut.
2. Indiquez dans `RB_TRUSTED_PROXIES` (fichier `.env`) l’adresse IP de l’intermédiaire **telle que le forum la voit**, par exemple la passerelle du réseau Docker du forum (souvent `172.18.0.1` ; `docker network inspect` la donne). Plusieurs adresses se séparent par des virgules. Sans cette variable, les en-têtes `X-Forwarded-*` sont ignorés, car n’importe quel visiteur pourrait les inventer.
3. Renseignez `RB_PUBLIC_URL` avec l’adresse publique en `https://` : le cookie de session est alors toujours marqué « Secure ».

Hors Docker, définissez ces variables dans la configuration du serveur web (par exemple `SetEnv RB_TRUSTED_PROXIES 127.0.0.1` avec Apache).

La connexion est limitée à 18 essais par adresse IP et à 10 essais par pseudo toutes les 15 minutes. Les pages envoient une politique de sécurité du contenu stricte et interdisent l’affichage du forum dans un cadre d’un autre site ; avec Apache, activez `mod_headers` pour que la page d’accueil statique en profite aussi (l’image Docker le fait). Les pièces jointes doivent avoir un contenu conforme à leur extension : un fichier `.png` qui n’est pas une image PNG est refusé.

## Prendre en main le forum

- **Membres** ouvre l’annuaire. Un profil présente la date d’inscription, le nombre de messages et les sujets ouverts par la personne.
- **Recherche** retrouve les discussions par leur titre ou le texte d’une réponse.
- **Nouveau sujet** se trouve dans chaque rubrique. **Répondre** et **Citer ce message** se trouvent dans chaque discussion ouverte.
- **Joindre un sondage** permet de saisir de deux à six choix à la création d’un sujet. Son titre sert de question. Chaque membre autorisé peut voter une fois. Fermer le sujet ferme aussi le vote.
- **Suivre ce sujet** ajoute la discussion à la liste personnelle **Sujets suivis**, accessible depuis la barre de connexion.
- **Signaler** sous un message permet de transmettre un motif à l’équipe de modération.
- L’index affiche les compteurs et le dernier message de chaque rubrique. La lecture est mémorisée dans le compte des membres et dans la session des invités.
- Les données du forum résident dans des tables SQL, ou des collections MongoDB, dont le nom commence par `rb_`. Sauvegardez la base et votre configuration privée pour transférer le forum vers un autre serveur ; `bin/sql-to-mongo.php` le copie d’un moteur SQL vers MongoDB.

## Repères dans les sources

Le [guide du code](DOCUMENTATION-CODE.md) suit une lecture et une publication de bout en bout et indique où modifier chaque module.

Le guide **FONCTIONNALITES.md** indique où essayer chaque famille de fonctions et explique la configuration des e-mails, de l’antispam externe, des liens lisibles et des plugins.

Après l’installation, `docker compose exec forum php /var/www/bin/diagnostic.php` vérifie la syntaxe des sources PHP de l’application, la connexion à la base configurée, les migrations, les requêtes des panneaux, l’index plein texte et le rendu du CAPTCHA. Sur un hébergement classique, lancez `php bin/diagnostic.php` depuis le dossier du projet.

| Emplacement | Contenu |
| --- | --- |
| `public/assets/theme.css` | Couleurs, typographie, tableaux, affichage mobile |
| `public/assets/` | Bandeau et icônes originaux, interface JavaScript |
| `public/api.php`, `app/` | Sessions, installation, comptes, lecture, publication et modération |
| `data/schema.sql`, `data/community.sql`, `data/pgsql/` | Schémas SQL communs MySQL/MariaDB et variantes PostgreSQL |
| `data/suite.sql`, `app/suite*.php` | Permissions, communauté, messagerie, fichiers, recherche et gestion des données |
| `data/seed.json` | Catégories initiales, rubriques et contenu d’exemple facultatif |
