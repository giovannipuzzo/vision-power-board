# Vision Power Board — Guide du code

Pour suivre un message de bout en bout, commencer par `public/assets/forum.js`. Sa fonction `compose()` affiche le formulaire, `RBEditor.mount()` y branche l’éditeur et `request()` transmet le contenu. Côté PHP, `writeAction()` dans `app/actions.php` enregistre le message. Les deux parcours détaillés plus bas donnent les points d’entrée de la lecture et de la publication.

## Deux façons d’exécuter le forum

| | Forum PHP avec base de données | Aperçu autonome |
| --- | --- | --- |
| Entrée | Le serveur sert `public/index.html`. Ce fichier charge les scripts de `public/assets/`. | Ouvrir `APERCU.html` dans un navigateur. Les scripts, les styles, les exemples et les images y sont intégrés. |
| Appels du navigateur | `request()` interroge `public/api.php`. | `request()` appelle `window.retroPreview.request()`, fourni par `makePreview(seed)`. |
| État | Les discussions et les comptes sont en base. La session PHP identifie le visiteur. | Les essais sont enregistrés dans le `sessionStorage` de l’onglet. Si le stockage échoue, l’état reste en mémoire et l’interface affiche un avertissement. |

Pour travailler sur le forum installé, modifier les fichiers sous `public/` et `app/`. Pour livrer la même évolution dans la démonstration, reporter le changement dans `APERCU.html`. Lorsqu’une action change de paramètres ou de résultat, vérifier aussi les fonctions locales `read()`, `write()` ou `previewSuite()`. L’archive contient l’aperçu distribué séparément sous le nom `Apercu-Vision-Power-Board.html`.

## Où intervenir

| Modification | Fichiers et points d’entrée |
| --- | --- |
| Navigation, index, listes et sujets | `public/assets/forum.js` interprète le fragment d’URL avec `route()`, charge les données dans `render()` et choisit la vue dans `views`. `app/boards.php` prépare les données de lecture; `app/persistence/board_index.php`, `board_home.php`, `forum_catalog.php`, `topic_list.php` et `topic_page.php` portent les requêtes des rubriques, des listes et du contenu des sujets, y compris les pièces jointes et réactions des messages. |
| Éditeur et affichage des messages | `public/assets/editor.js` expose `RBEditor.mount`, `RBEditor.rich` et `RBEditor.files`. Les styles de la barre d’outils, de la zone de saisie et de l’aperçu sont dans `public/assets/theme.css`. |
| Bannière, liens de navigation et pied de page | `public/index.html` contient la structure et le nom du forum. Dans `public/assets/theme.css`, `.masthead` dimensionne la bannière et utilise `public/assets/vision-banner.png`. `forum.js` renseigne l’indicateur de performance. |
| Comptes et installation | `app/bootstrap.php` gère la configuration, la connexion à la base (PDO ou MongoDB), les sessions et les validations communes. `app/persistence/accounts.php` définit le dépôt de comptes et son adaptateur PDO pour l’authentification, les profils, l’annuaire et les rôles. `app/persistence/metadata.php` isole les métadonnées JSON. `app/setup.php` initialise les tables et le premier compte administrateur. |
| Publication, modération et administration | `app/actions.php` traite notamment `create`, `reply` et `moderate`. `app/persistence/publication.php` regroupe les écritures de sujets, de sondages et de messages; `attachments.php` gère les données binaires des pièces jointes. `app/community.php` traite les règles des votes, suivis, signalements, déplacements et panneaux; `app/persistence/community.php` et `administration.php` portent leurs accès aux données et le journal d’actions. |
| Permissions, services et administration avancée | `app/suite.php` regroupe les règles par rubrique et des services partagés. `app/suite_views.php` prépare les lectures et les exports. `app/suite_actions.php` traite les écritures préfixées par `x_`. `public/assets/suite-ui.js` construit les écrans correspondants. |
| Membres en ligne et services personnels | `public/assets/presence.js` actualise le panneau. `liveMembers()` dans `app/presence.php` applique les règles de visibilité; `app/persistence/presence.php` fournit les lectures et écritures de présence. `app/persistence/member_services.php` regroupe la messagerie privée, les notifications, le calendrier et les favoris. |
| Langues | `public/assets/languages.js` contient le dictionnaire et `RBLang.apply()`. Le parcours de traduction exclut les zones de saisie et le texte des contributions. |
| E-mails et extensions | `bin/mail.php` traite la file `rb_outbox` avec `deliverMail()` dans `app/mailer.php`. Les manifestes JSON dans `plugins/` sont lus par `pluginCatalog()` dans `app/suite_actions.php`. |

## Navigation du profil

Dans `public/assets/forum.js`, `member()` construit toutes les fiches à partir des données publiques de la route `member` et transmet le membre affiché à `RBSuite.profileLayout()`. Les pseudos et la barre du haut ouvrent la même vue. Le menu relie la vue d’ensemble et les sujets ouverts à l’identifiant consulté, y compris après rechargement ou changement de page.

Dans `public/assets/suite-ui.js`, `profileTabs` définit les vues publiques et `communityGroup` les outils communs. Si la fiche appartient au membre connecté, le menu ajoute les préférences et les rubriques de `personalGroups`. Les services personnels utilisent la session courante côté serveur dans `app/suite_views.php`. Les liens directs `#following` et `#plus?tab=…` restent utilisables. Le formulaire `x_profile` distingue les informations publiques et les coordonnées privées.

## Lire une discussion

Prenons la route `#topic/42?page=last`, pour un sujet d’identifiant 42.

1. `render()` appelle `route()`, puis `request('topic', …)`. Pour le forum installé, la requête cible `api.php?action=topic&id=42&page=last&page_footer=1`. À chaque navigation, `renderId` change. Une réponse arrivée après un changement de page est écartée.
2. `public/api.php` charge le membre courant et appelle `readPage()`. Dans `app/boards.php`, le cas `topic` confie la lecture à `topicPage()`. Cette fonction vérifie la rubrique du sujet, choisit la page et charge jusqu’à douze messages, dans l’ordre de leur identifiant.
3. `recordRead()` enregistre le dernier message de la page lue. `topicExtras()` enrichit les messages, notamment avec les pièces jointes. Le navigateur reçoit les données du sujet, les messages et la pagination dans `data`.
4. La vue `topic()` assemble la discussion. `RBEditor.rich()` transforme le corps de chaque message en HTML d’affichage. Pour modifier uniquement le rendu d’une citation, partir de cette fonction et des règles `.posttext blockquote`.

Les liens lisibles suivent le même parcours. Les règles de `public/.htaccess` conduisent à `public/permalink.php`, qui renseigne `data-start` dans la page HTML pour que le routeur ouvre la rubrique ou le sujet demandé.

## Publier depuis l’éditeur visuel

| Étape | Ce qui circule |
| --- | --- |
| Saisie | `compose()` crée un formulaire `create` ou `reply` avec un champ `textarea[name="body"]`. `RBEditor.mount()` ajoute la zone éditable, les outils et le sélecteur de pièces jointes. |
| Passage du visuel au texte | `encodeChildren()` et `sourceOf()` convertissent le DOM éditable en source. Par exemple, une liste numérotée devient `[ol][li]Premier[/li][li]Deuxième[/li][/ol]`. Le champ `body` contient cette source, même lorsqu’il est masqué en mode visuel. |
| Aperçu et limites | `rich()` interprète la source pour la prévisualisation et pour les messages publiés. Le compteur inclut les balises dans la limite de 10 000 caractères. `RBEditor.files()` lit au plus quatre pièces de 512 Kio chacune pour leur transmission en JSON. |
| Envoi | Le gestionnaire `submit` de `forum.js` collecte le formulaire et les pièces jointes. Pour `create`, `id` désigne la rubrique et `title` contient le titre. Pour `reply`, `id` désigne le sujet. `request()` envoie le JSON avec l’en-tête `X-CSRF-Token` issu de `meta.csrf`. |
| Écriture | `writeAction()` contrôle le membre, le texte et les droits d’écriture. La transaction crée le sujet si nécessaire, insère le message et associe les pièces jointes. Pour une réponse, elle vérifie sous verrou que le sujet est ouvert. L’invalidation du cache a lieu avant la validation de la transaction. |
| Retour | Le serveur renvoie dans `data` l’identifiant du sujet (`id`) et celui du message (`post_id`). Le navigateur s’en sert pour ouvrir la discussion au bon endroit. En cas d’exception, `api.php` annule la transaction encore ouverte et renvoie un message d’erreur. |

**Pour ajouter une commande de mise en forme**, relier le bouton de la barre à la balise produite par `sourceOf()`, puis prendre en charge cette balise dans `rich()`. Ces trois éléments se trouvent dans `editor.js`. Passer ensuite de Visuel à BBCode, revenir en mode Visuel, publier et rouvrir le sujet. Ce parcours révèle une mise en forme qui fonctionne pendant la frappe mais se perd à l’enregistrement.

## Contrat de l’API

| Appel | Traitement |
| --- | --- |
| `GET` avec `action=home`, `forum`, `topic` ou `search` | `readPage()` renvoie les données utiles à la vue. La réponse ordinaire contient `ok`, `meta` et `data`. |
| `GET` avec `action=plus&tab=inbox` | `suiteView()` charge le service choisi par `tab`, ici la messagerie privée du membre connecté. |
| `POST` avec `action=create` ou `reply` | `writeAction()` reçoit le corps JSON après validation du jeton de session par `api.php`. Les opérations `x_*` sont dirigées vers `suiteWrite()`. |
| `GET` ou `POST` avec `action=presence` | `liveMembers()` lit les activités. Le POST peut aussi enregistrer celle du membre. La réponse dédiée contient `ok` et `data.online`. |
| `GET` avec `action=stream` | `suiteStream()` produit directement le contenu demandé, par exemple une pièce jointe avec `format=file` ou un flux RSS. Les formats `sql` et `sqlzip` appellent `sendForumBackup()` dans `app/backup.php`. Après vérification du rôle administrateur, `writeForumSql()` parcourt la base par lignes. Le ZIP est finalisé dans le répertoire temporaire PHP avant l’envoi au navigateur. |

Dans le gestionnaire de formulaire du navigateur, une réponse au sujet 42 peut se lire ainsi. Cet exemple utilise la fonction `request()` locale à `forum.js` dans le contexte d’une session connectée.

```js
const result = await request('reply', {}, {
  id: 42,
  body: 'Merci pour le [b]guide[/b].',
  files: []
});
// result.data.id désigne le sujet 42, result.data.post_id le nouveau message.
```

`problem()` dans `app/bootstrap.php` lève une `BoardError` avec un statut HTTP et un message destiné à l’interface. Par exemple, un sujet fermé renvoie un conflit HTTP 409 lorsqu’un membre essaie d’y répondre. `request()` transmet le message d’erreur au formulaire.

## Note d’accueil

Le tableau de bord lit le texte et son état de publication pour les administrateurs. Le formulaire appelle `x_home_note`, qui enregistre ensemble les champs `text` et `published` dans `rb_v3_meta` avec la clé `home_note`, puis consigne l’action dans le journal. `publicHomeNote()` transmet le texte publié à l’index normal et à l’index Lo-Fi. Cette lecture se fait en dehors du cache des rubriques afin que la publication ou le retrait prenne effet dès la prochaine consultation.

## Données, permissions et cache

Quatre moteurs sont pris en charge : MySQL, MariaDB et PostgreSQL par PDO, MongoDB par `MongoAdapter`. `connection()` dans `app/bootstrap.php` renvoie l’un ou l’autre selon `driver`, et le code métier (`app/*.php`) ne contient plus aucune requête : il passe par les dépôts de `app/persistence/`. Chaque fichier y déclare une interface et son implémentation PDO (`Pdo…Repository`) ; `app/persistence/mongodb/` contient les implémentations MongoDB (`Mongo…Repository`) et `app/persistence/factories.php` choisit l’implémentation selon la connexion. Les différences de dialecte SQL restent regroupées dans `app/database.php` et `data/pgsql/`.

**Ajouter une requête.** Déclarer la méthode dans l’interface, l’écrire dans la classe PDO puis dans la classe MongoDB, et l’appeler depuis le code métier par la fabrique (`topicPageRepository($db)->…`). Ne jamais appeler `sql()`, `one()` ou `countSql()` hors de `app/persistence/` : ces fonctions n’existent que pour PDO.

**Modèle MongoDB** (`app/persistence/mongodb/adapter.php`) :

- Les collections portent le nom des tables (`rb_members`, `rb_posts`…) et leurs documents les mêmes champs. `MongoAdapter::TABLES` décrit chaque collection : identifiant entier, index uniques (clés composées, pseudos sans casse avec la collation `fr` de force 2) et index plein texte.
- Les identifiants restent des entiers, tirés de la collection `rb_counters` hors transaction comme un `AUTO_INCREMENT`, et recopiés dans `_id`. Les dates sont des chaînes UTC `AAAA-MM-JJ HH:MM:SS`, sauf `rb_live_sessions.last_seen`.
- `rb_v3_meta.payload` reste une chaîne JSON, car les clés libres peuvent contenir `.` ou `$`. Pour les sujets, le champ `important` en est recopié afin de trier les listes.
- Les transactions (`beginTransaction()`, `commit()`, `rollBack()`, même interface que PDO) exigent un jeu de réplicas : `compose.mongodb.yaml` en démarre un à un nœud. `lock()` remplace `SELECT … FOR UPDATE` : il écrit dans le document pour que deux transactions concurrentes entrent en conflit. MongoDB rejette alors immédiatement la seconde ; `public/api.php` répond 409 « Réessayez » (`transientConflict()`).
- `acquireLock()` et `releaseLock()` remplacent `GET_LOCK` et `pg_advisory_lock` avec la collection `rb_locks`.
- Le cache de l’index porte un numéro de version, incrémenté par `invalidateBoardIndex()` puis à nouveau après la validation de la transaction (`afterCommit()`), afin qu’un index calculé pendant une écriture ne soit jamais servi.
- La recherche avancée combine l’index `$text` (mots, sans casse ni accents) et une recherche de sous-chaîne, comme `MATCH … AGAINST` et `LIKE` sous MySQL.

**Sauvegardes.** Sous SQL, `app/backup.php` produit un script SQL (brut ou en ZIP). Sous MongoDB, `app/json_backup.php` produit un ZIP qui contient `manifest.json` et un fichier JSON par collection, lu dans un instantané cohérent ; `bin/restore.php` le restaure. `bin/sql-to-mongo.php` écrit la même archive depuis un forum SQL, ce qui permet de passer à MongoDB en conservant tous les identifiants.

Les relations principales suivent l’ordre catégorie → rubrique → sujet → message. Les colonnes de liaison sont respectivement `rb_forums.category_id`, `rb_topics.forum_id` et `rb_posts.topic_id`. L’auteur d’un message est référencé par `rb_posts.member_id`. Son texte source est conservé dans `rb_posts.body`.

| Fichier | Données à y chercher |
| --- | --- |
| `data/schema.sql` | Membres, catégories, rubriques, sujets, messages, marqueurs de lecture et paramètres d’installation. |
| `data/community.sql` | Suivis, signalements, options et votes de sondage, journal d’administration. |
| `data/suite.sql` | Pièces jointes, messages privés, favoris, notifications, file d’e-mails et métadonnées JSON dans `rb_v3_meta`. |
| `data/presence.sql` | Sessions actives récentes dans `rb_live_sessions`, utilisées par le panneau des membres en ligne. |
| `data/seed.json` | Définition des catégories et rubriques initiales, ainsi que des membres et discussions d’exemple. |

**Accès aux rubriques.** `grants()` calcule les identifiants accessibles au visiteur. `forumGate()` parcourt la rubrique et ses parents en tenant compte du rôle et des groupes. Pour une nouvelle lecture de sujet, reprendre `getTopic()`. Pour une publication dans une rubrique, suivre l’appel à `needForum(…, 'write')` dans `writeAction()`.

**Cache de l’index.** `buildBoardIndex()` calcule les totaux communs. `cachedBoardIndex()` conserve cet instantané jusqu’à 60 secondes dans `rb_v3_meta`. `boardHome()` filtre ensuite les rubriques pour le visiteur et ajoute les indications de lecture. Si une nouvelle opération modifie les totaux ou la structure, appeler `invalidateBoardIndex()` dans la transaction qui réalise l’écriture.

**Pied de page.** `cache_build_ms` mesure la construction de l’index. Sur les autres pages, `latestIndexTiming()` retrouve la dernière mesure pour `page_footer=1`. Le temps de traitement de la requête en cours provient de l’en-tête HTTP `Server-Timing`. Ces deux durées ont des origines distinctes.

## Vérifier une modification

- **Éditeur.** Dans l’aperçu, choisir un pseudo, publier un sujet avec une liste et un lien, puis répondre avec une citation. Rouvrir la discussion et vérifier le rendu publié.
- **Permissions.** Sur une installation d’essai, comparer la même rubrique depuis un compte autorisé et un compte restreint. Vérifier la liste de l’index et l’ouverture directe du sujet.
- **Base de données.** `installBoard()` crée le schéma initial. Pour une base déjà installée, suivre les marqueurs de version et les mises à niveau de `upgradeCommunity()` et `upgradeSuite()`. Tester l’installation neuve et la mise à jour d’une base d’essai existante. Sous MySQL et MariaDB, déclarer `COLLATE=utf8mb4_unicode_ci` sur toute nouvelle table : sans cette mention, le serveur applique sa collation par défaut et les jointures sur `rb_members.username` échouent. `alignSuiteCollation()` corrige les tables créées avant cette règle.
- **Diagnostic du serveur.** Depuis la racine d’une installation configurée, exécuter `php bin/diagnostic.php`. Avec Docker Compose, utiliser `docker compose exec forum php /var/www/bin/diagnostic.php`. Ce diagnostic couvre notamment la syntaxe PHP, l’accès à la base de données, plusieurs lectures publiques et administratives, la recherche plein texte et le rendu du CAPTCHA.
- **Les moteurs SQL.** Avec Docker Desktop démarré, exécuter `python tests/database_smoke.py` depuis la racine du projet, ou `python tests/database_smoke.py pgsql` pour un seul moteur. Pour MySQL, MariaDB puis PostgreSQL, le script démarre une installation isolée, installe le forum, lance le diagnostic, publie un sujet avec pièce jointe, cherche, modifie, sauvegarde en ZIP et restaure dans une base vide.
- **Parité entre les quatre moteurs.** `python tests/parity_scenario.py mysql pgsql mariadb mongodb` rejoue sur chaque moteur le même scénario de 130 appels (installation, inscription, publication, sondage, pièce jointe, recherche, modération, messagerie, administration, import, maintenance…) et enregistre les réponses normalisées dans `tests/out/`. Sous MongoDB, il télécharge aussi la sauvegarde JSON, la restaure et vérifie que le forum relu est identique. `--compare tests/out/mysql.json tests/out/mongodb.json` liste les écarts ; il ne doit y en avoir aucun. Avec `--migrate`, chaque forum SQL est en plus copié vers une base MongoDB neuve par `bin/sql-to-mongo.php` puis `bin/restore.php`, et relu de la même façon. Les conteneurs et volumes des essais sont supprimés à la fin.

Les procédures de démarrage, la configuration et les commandes Docker figurent dans `INSTALLATION.md`. Les réglages accessibles dans le forum sont décrits dans `FONCTIONNALITES.md`.

## Modération d’un message

Les routes `#edit_post/42?post=73` et `#delete_post/42?post=73` chargent le message 73 du sujet 42. Dans `app/suite.php`, `postModerationRights()` combine le rôle, la modération locale et les réglages indépendants `edit_posts` et `delete_posts` de la rubrique. La réponse de lecture expose ces deux droits dans `data.post_rights`.

Les actions POST `x_edit_post` et `x_delete_post` passent par `moderatePost()` dans `app/suite_actions.php`. La transaction verrouille le sujet, vérifie les droits actuels et compare `original_body` au corps enregistré. La suppression nettoie les références au message, traite le dernier message après confirmation explicite, invalide l’index et inscrit l’opération dans le journal. L’aperçu reproduit ces opérations dans `previewSuite()`.

