# Vision Power Board

**Vision Power Board** est un forum de discussion complet écrit en PHP. Il fonctionne avec **MySQL, MariaDB, PostgreSQL ou MongoDB** et se lance en une commande avec Docker.

Il couvre tout ce qu’on attend d’un forum moderne :
- rédaction visuelle ou en BBCode ;
- sous-forums imbriqués et permissions par groupe ;
- messagerie privée, notifications et membres en ligne en temps réel ;
- outils de modération et protection antispam multicouche ;
- administration complète avec import, archivage et sauvegardes.

> 💡 Pour un premier aperçu sans rien installer, ouvrez [`APERCU.html`](APERCU.html) dans un navigateur. Cette version autonome fonctionne avec des données d’exemple stockées dans l’onglet.

---

## Sommaire

- [Points forts](#points-forts)
- [Fonctionnalités](#fonctionnalités)
- [Bases de données prises en charge](#bases-de-données-prises-en-charge)
- [Démarrage rapide avec Docker](#démarrage-rapide-avec-docker)
- [Sauvegarde, restauration et migration](#sauvegarde-restauration-et-migration)
- [Architecture du projet](#architecture-du-projet)
- [Tests](#tests)
- [Documentation](#documentation)

---

## Points forts

| | |
| --- | --- |
| 🗄️ **4 moteurs de base de données** | MySQL 8.4, MariaDB, PostgreSQL et MongoDB 8.0. Le comportement est identique sur les quatre, ce que vérifie un scénario de 130 étapes. |
| 🐳 **Installation en une commande** | `docker compose up -d --build`, puis l’assistant d’installation dans le navigateur. |
| ✍️ **Éditeur riche** | Mode visuel ou BBCode, aperçu en direct, coloration du code et pièces jointes. |
| 🛡️ **Sécurité intégrée** | CAPTCHA, question de contrôle, score antispam, blocage IPv4/IPv6 et sanctions graduées. |
| ⚡ **Temps réel** | Messagerie actualisée toutes les 5 s et membres en ligne toutes les 30 s. |
| 📱 **Partout** | Affichage mobile, vue Lo-Fi sans JavaScript, interface en français et en anglais. |
| 🔌 **Extensible** | Plugins JSON et événements serveur PHP. |

---

## Fonctionnalités

### ✍️ Rédaction des messages

- **Éditeur visuel par défaut**, avec un mode **BBCode** pour voir le texte source et un **aperçu** qui suit la saisie dans les deux modes.
- Barre d’outils : gras, italique, soulignement, barré, listes à puces ou numérotées, citations, blocs de code, liens (**Ctrl+K**) et émoticônes.
- **Coloration syntaxique** des blocs de code (mots-clés, nombres, chaînes, commentaires).
- HTML limité à un sous-ensemble rédactionnel sûr : les scripts et les attributs libres sont retirés du rendu.
- Jusqu’à **4 pièces jointes** de 512 Kio chacune par message.
- Limite de 10 000 caractères par message, balises comprises.
- **Sondages** de six réponses au maximum, avec un vote par membre.
- **Message solution** : l’auteur du sujet ou un modérateur marque la réponse qui résout la question, et peut revenir sur ce choix.
- **BBCodes personnalisés** (par exemple `surligne=mark` donne `[surligne]…[/surligne]`) et **packs de smileys** personnalisés.

### 🗂️ Organisation du forum

- Catégories et rubriques, avec des **sous-forums imbriqués sans limite de profondeur**. Les cycles sont refusés.
- La **dernière publication** de chaque rubrique est affichée sur l’index.
- **Rubriques de redirection** vers une URL HTTP ou HTTPS.
- **Corbeille réservée à l’équipe** : le sujet garde en mémoire sa rubrique d’origine et peut être restauré.
- **Gabarits** classique, compact et cartes, réglables pour tout le forum ou par rubrique.
- **Note d’accueil** affichée au-dessus des rubriques pour tous les visiteurs.

### 👥 Groupes et permissions

- Groupes de base : `guests`, `members`, `moderator` et `admin`. Vous pouvez ajouter vos propres groupes.
- Un compte peut appartenir à **plusieurs groupes**.
- **ACL par rubrique**, avec des droits de lecture et de publication distincts. Les restrictions d’un parent s’appliquent à ses descendants.

### 🛡️ Sécurité et antispam

- **CAPTCHA** et **question de contrôle** personnalisable.
- **Délai minimal** entre deux publications (anti-flood).
- **Mots et pseudos interdits**, et **score antispam** calculé à partir des liens et des termes interdits.
- **Blocage d’adresses IPv4 et IPv6**.
- **Service antispam externe** facultatif (`RB_SPAM_URL`, API JSON). S’il ne répond pas, le filtre local prend le relais.
- **Journal du filtre** listant les publications refusées.
- **Sanctions graduées** : avertissement motivé, suspension de publication datée, bannissement, marquage comme spammeur.
- Mots de passe stockés sous forme d’empreintes, et conflits d’écriture concurrente gérés proprement (réponse 409 « Réessayez »).

### 🔨 Modération

- **Modérateurs globaux** (groupe Modérateur) et **modérateurs locaux** nommés par rubrique.
- Sur un sujet : **déplacer** (avec un lien de redirection facultatif dans la rubrique d’origine), **fermer**, **épingler**, **marquer important** et **archiver**.
- **Scinder un sujet** : les réponses choisies partent dans une nouvelle discussion.
- **Modifier ou supprimer un message**. Ces droits sont activés rubrique par rubrique pour les modérateurs, et l’auteur comme les pièces jointes sont conservés.
- **Signalements** : un membre envoie un motif, puis l’équipe traite le dossier depuis le panneau de modération.
- **Journal d’administration** de toutes les opérations de modération et d’administration.

### 💬 Communauté

- **Profils** : choix parmi six avatars, signature, champs de profil définis par l’administration, coordonnées privées.
- **Rangs** selon le nombre de messages, et **karma** grâce au bouton **Utile +1**, qu’on peut retirer.
- **Membres en ligne** sur les 15 dernières minutes, actualisés toutes les 30 s.
  - Vue par catégorie, par rubrique et par discussion, avec la dernière page consultée.
  - Les lieux privés apparaissent sous le libellé « Parcourt le forum ».
- **Messagerie privée** actualisée toutes les 5 s quand elle est visible. Chaque participant peut **exporter ses messages en JSON**.
- **Notifications** : suivi de sujets, alertes de réponse, compteurs actualisés toutes les 15 s.
- **Favoris** pour garder un message précis.
- **Calendrier** d’événements datés.
- **Notifications par e-mail** facultatives, avec confirmation d’adresse par code et envoi par file SMTP (STARTTLS ou TLS).

### 🔎 Recherche et lecture

- **Recherche avancée** : texte intégral, auteur, rubrique et date.
- Index plein texte propres à chaque moteur : FULLTEXT sous MySQL et MariaDB, GIN sous PostgreSQL, `$text` sous MongoDB. Une recherche par sous-chaîne complète les résultats pour les termes courts.
- **Sujets non lus**, grâce aux marqueurs de lecture.
- **Flux RSS 2.0 et Atom 1.0** des discussions publiques.
- **URL lisibles** (`sujet/42/titre-du-sujet`, `forum/3/le-cafe`) et **permaliens** (`permalink.php?id=42`).
- **Vue Lo-Fi** : index et sujets paginés en HTML pur, sans JavaScript.

### 🎨 Personnalisation et accessibilité

- Interface en **français et en anglais**. Un libellé sans traduction s’affiche en français.
- **Affichage mobile** avec menus adaptés.
- **Éditeur d’apparence** : couleur des bandeaux, gabarit global et par rubrique, groupes, champs de profil, codes personnalisés et smileys.

### ⚙️ Administration

- **Tableau de bord** : compteurs de sujets, de messages et de membres, activité, modération.
- **Import de sujets** en JSON ou CSV, par lots de 500 au maximum.
- **Délestage** : les discussions inactives partent à la corbeille.
- **Archivage** : les discussions passent en lecture seule.
- Les traitements en masse épargnent les sujets épinglés et importants.
- **Sauvegardes complètes** : export SQL (ZIP ou brut) sous MySQL, MariaDB et PostgreSQL, et export **JSON en ZIP** sous MongoDB.
- **Diagnostic** (`bin/diagnostic.php`) : syntaxe PHP, connexion, migrations, requêtes, index plein texte et CAPTCHA.
- **Mesures de performance** en pied de page : temps de génération serveur et état du cache de l’index (« alimenté » ou « réutilisé », durée de 60 s, invalidé dès qu’une opération est validée).

### 🔌 Extensions

- **Plugins JSON** dans `plugins/`, activés depuis l’administration. Deux sont fournis : `rank` pour les rangs et `welcome` pour un message d’accueil.
- **Plugins serveur PHP** déclenchés par l’événement `post.created` pendant la transaction de publication.

```json
{"id":"club","name":"Club du samedi","hook":"home","text":"Les inscriptions au club du samedi sont ouvertes."}
```

---

## Bases de données prises en charge

| Moteur | Fichier Compose | Recherche plein texte | Sauvegarde |
| --- | --- | --- | --- |
| MySQL 8.4 | `compose.yaml` | FULLTEXT | SQL (ZIP) |
| MariaDB | `compose.mariadb.yaml` | FULLTEXT | SQL (ZIP) |
| PostgreSQL | `compose.postgresql.yaml` | GIN | SQL (ZIP) |
| MongoDB 8.0 | `compose.mongodb.yaml` | `$text` | JSON (ZIP) |

Le code métier ne contient aucune requête SQL. Chaque accès aux données passe par un **dépôt** (repository) qui existe en deux implémentations : `Pdo*` pour les moteurs SQL et `Mongo*` pour MongoDB.

Sous MongoDB, le forum utilise un **jeu de réplicas à un nœud**, nécessaire aux transactions. Les identifiants sont des entiers générés par compteurs, ce qui garde des URL identiques à celles des versions SQL.

---

## Démarrage rapide avec Docker

Prérequis : [Docker Desktop](https://www.docker.com/products/docker-desktop/).

```powershell
git clone https://github.com/giovannipuzzo/vision-power-board.git
cd vision-power-board
Copy-Item .env.example .env   # puis donnez des valeurs privées à MYSQL_PASSWORD, MYSQL_ROOT_PASSWORD et INSTALL_KEY
docker compose up -d --build
```

Ouvrez ensuite **http://localhost:8080**, saisissez la clé d’installation, puis choisissez un pseudo et un mot de passe administrateur. Les discussions d’exemple sont facultatives.

Pour un autre moteur, renseignez `DB_NAME`, `DB_USER`, `DB_PASSWORD` et `DB_ADMIN_PASSWORD` dans `.env`, puis choisissez le fichier Compose correspondant :

```powershell
docker compose -f compose.mariadb.yaml up -d --build
docker compose -f compose.postgresql.yaml up -d --build
docker compose -f compose.mongodb.yaml up -d --build
```

Pour activer l’envoi d’e-mails, configurez les variables `RB_SMTP_*` et `RB_MAIL_FROM` dans `.env`, puis lancez :

```powershell
docker compose --profile mail up -d --build
```

L’installation sur un hébergement PHP classique (PHP 8.1 ou plus récent, avec une base SQL) est décrite dans [INSTALLATION.md](INSTALLATION.md).

---

## Sauvegarde, restauration et migration

| Action | Commande |
| --- | --- |
| Exporter le forum | **Administration → Gestion des données** (SQL en ZIP, ou JSON en ZIP sous MongoDB) |
| Restaurer une archive JSON dans MongoDB | `php bin/restore.php archive.zip [--replace]` |
| Migrer un forum SQL vers MongoDB | `php bin/sql-to-mongo.php archive.zip`, puis `bin/restore.php` côté MongoDB |
| Vérifier l’installation | `php bin/diagnostic.php` |

L’archive JSON contient un `manifest.json` et un fichier JSON par collection, y compris les pièces jointes et les empreintes de mots de passe. Elle doit être conservée en lieu sûr.

---

## Architecture du projet

```
├── app/                    Logique métier (sans SQL)
│   ├── persistence/        Dépôts PDO et MongoDB, fabrique de dépôts
│   │   └── mongodb/        Adaptateur MongoDB et dépôts Mongo*
│   ├── json_backup.php     Export et restauration JSON
│   └── …                   Actions, vues, sécurité, présence, e-mails
├── bin/                    Outils en ligne de commande
│   ├── diagnostic.php      Vérification de l’installation
│   ├── mail.php            Traitement de la file d’e-mails
│   ├── restore.php         Restauration d’une archive JSON
│   └── sql-to-mongo.php    Migration SQL → MongoDB
├── config/                 Exemple de configuration
├── docker/                 Scripts d’initialisation des conteneurs
├── plugins/                Plugins JSON (rank, welcome)
├── public/                 Racine web (index.html, api.php, assets)
├── tests/                  Tests de fumée et de parité entre moteurs
├── compose*.yaml           Profils Docker par moteur
├── Dockerfile              Image PHP 8.4 + Apache + pdo_mysql/pdo_pgsql/mongodb
└── APERCU.html             Aperçu autonome du forum
```

---

## Tests

Deux scripts Python vérifient le forum contre une instance Docker en marche :

- `tests/database_smoke.py` : installe le forum dans des conteneurs isolés (MySQL, MariaDB, PostgreSQL), teste les échanges HTTP puis la restauration de la sauvegarde SQL.
- `tests/parity_scenario.py` : scénario de **130 étapes** joué sur chaque moteur, dont les résultats sont comparés à ceux de MySQL. L’option `--migrate` vérifie aussi la migration SQL → MongoDB.

Dernier résultat : **0 différence** entre MySQL et PostgreSQL, MariaDB et MongoDB. La sauvegarde JSON puis sa restauration, ainsi que la migration depuis chaque moteur SQL, redonnent des lectures identiques.

---

## Documentation

| Document | Contenu |
| --- | --- |
| [INSTALLATION.md](INSTALLATION.md) | Installation avec Docker ou sur un hébergement, MongoDB, mise à jour, sauvegarde et migration |
| [FONCTIONNALITES.md](FONCTIONNALITES.md) | Guide détaillé de chaque fonctionnalité, écran par écran |
| [DOCUMENTATION-CODE.md](DOCUMENTATION-CODE.md) | Parcours du code de bout en bout et repères pour modifier chaque module |
| [APERCU.html](APERCU.html) | Démonstration autonome dans le navigateur |
