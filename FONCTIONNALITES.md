# Vision Power Board · Guide des fonctionnalités

Le [guide du code](DOCUMENTATION-CODE.md) suit une lecture et une publication de bout en bout et indique où modifier chaque module.

Ouvrez **APERCU.html** pour essayer le forum avec des données locales. Après connexion, **Mon profil** ouvre votre fiche et les sujets que vous avez créés. Sur téléphone, touchez **Menu du profil** pour changer de rubrique.

| Rubrique du profil | Accès |
| --- | --- |
| Mon compte | Vue d’ensemble, sujets ouverts et préférences. Dans les préférences, vous pouvez modifier votre fiche publique et vos coordonnées privées. |
| Échanges | Messagerie privée et notifications. |
| Discussions | Sujets suivis et messages ajoutés aux favoris. |
| Communauté | Recherche avancée, calendrier, membres en ligne, flux RSS et Atom, mode Lo-Fi et langue d’affichage. |

Un invité accède aux outils publics par **Communauté**. Cliquez sur un pseudo pour ouvrir la même présentation que dans **Mon profil**. **Vue d’ensemble** et **Sujets ouverts** concernent toujours le membre affiché. Les préférences, la messagerie, les notifications, les favoris et le suivi figurent sur votre propre fiche après connexion. Depuis la fiche d’un autre membre, **Message privé** permet de le contacter si votre compte autorise l’envoi.

**Essayer l’administration** donne accès aux réglages de démonstration. Sur le forum installé, connectez-vous avec le compte créé lors de l’installation et ouvrez **Administration**. Sur téléphone, ouvrez **Menu du panneau** pour choisir une commande.

| Domaine | Où le trouver et quoi essayer |
| --- | --- |
| Messages | Dans une rubrique, choisissez **Nouveau sujet** ou **Répondre**. La barre propose gras, italique, soulignement, lien, citation, émoticônes, bloc de code, mode visuel et aperçu. Ajoutez jusqu’à quatre fichiers de 512 Kio chacun. L’auteur du sujet et les modérateurs peuvent choisir un message comme solution et revenir sur ce choix. |
| Forums | **Forums et catégories** crée les catégories et les rubriques. Dans **Hiérarchie et permissions**, choisissez un parent, un type et un gabarit. Les sous-forums peuvent s’imbriquer sans plafond de profondeur configuré. Le forum refuse un cycle. L’index affiche la dernière publication de chaque rubrique. Une redirection accepte une URL HTTP ou HTTPS. |
| Corbeille | Créez une rubrique ordinaire, puis donnez-lui le type **Corbeille réservée à l’équipe**. Depuis un sujet, **Vers la corbeille** mémorise sa rubrique d’origine. Un modérateur global ou un administrateur peut le restaurer. |
| Protection | **Sécurité et groupes** configure le CAPTCHA, la question et sa réponse, le délai entre publications, les mots et pseudos interdits, le seuil antispam et les adresses IPv4/IPv6 bloquées. Le journal du filtre indique les publications refusées. Une sanction peut être un avertissement motivé, une suspension de publication datée, un bannissement ou le marquage comme spammeur. |
| Groupes et ACL | Définissez les noms des groupes supplémentaires dans **Personnalisation**, puis attribuez-les dans **Sécurité et groupes**. Un compte peut appartenir à plusieurs groupes. Chaque rubrique distingue la lecture et la publication. Les listes sont séparées par des virgules. Les restrictions d’un parent s’appliquent aux descendants. Les groupes de base incluent `guests`, `members`, `moderator` et `admin`. |
| Signalements et journal | Le lien **Signaler** transmet un motif et le message concerné. Dans le panneau de modération, l’équipe peut ouvrir ce message et traiter le dossier. Le journal conserve les opérations d’administration et de modération. |
| Notifications | **Suivre ce sujet** prévient des réponses. **Mon profil → Échanges → Notifications** regroupe les alertes. **Ajouter aux favoris** conserve un message précis. **Communauté → Flux et affichage** propose les flux RSS 2.0 et Atom 1.0 des discussions publiques. Les e-mails sont facultatifs. |
| Communauté | **Mes préférences** permet de choisir un avatar parmi les six proposés, une signature, une adresse privée et les champs de profil définis par l’administration. Les rangs dépendent du nombre de messages. **Utile +1** donne un point de karma à l’auteur et peut être retiré. Sur l’index, **Membres en ligne** affiche le pseudo et la dernière page consultée. Cliquez sur un titre de catégorie ou sur son compteur pour voir ses lecteurs, y compris ceux des discussions de cette catégorie. Une rubrique indique qui la parcourt ou lit ses sujets. Chaque discussion affiche ses propres lecteurs. Les vues se rafraîchissent toutes les 30 secondes et couvrent les 15 dernières minutes. Les visiteurs peuvent consulter la liste, qui recense les membres connectés. Les pages privées et les lieux auxquels le visiteur n’a pas accès apparaissent sous le libellé **Parcourt le forum**. |
| Messagerie instantanée et privée | Ouvrez **Messagerie**, choisissez le pseudo du destinataire et envoyez un message. La conversation ouverte s’actualise toutes les cinq secondes lorsqu’elle est visible. La barre des comptes connectés actualise notifications et compteur de messages toutes les quinze secondes. **Exporter mes messages** produit un JSON réservé au participant connecté. |
| Modération | Le groupe **Modérateur** intervient globalement. Dans **Hiérarchie et permissions**, attribuez des pseudos à une rubrique pour une modération locale. Dans le sujet, déplacez, fermez, épinglez, marquez important ou archivez. Lors d’un déplacement, une case conserve un lien dans la rubrique d’origine. **Scinder le sujet** déplace les réponses choisies dans une nouvelle discussion. Le premier message reste dans la discussion initiale. |
| Recherche | **Recherche → Recherche avancée** combine texte intégral, auteur d’un message, rubrique et date. **Sujets non lus** utilise les marqueurs de lecture. En production, la recherche utilise les index plein texte du moteur (FULLTEXT sous MySQL et MariaDB, GIN sous PostgreSQL, `$text` sous MongoDB) et un complément par sous-chaîne pour les termes courts. |
| Personnalisation | Français et anglais pour les principales commandes et les menus, avec repli en français pour les libellés sans traduction. Affichage mobile, vue Lo-Fi et gabarits classique, compact et cartes. L’éditeur d’apparence règle la couleur des bandeaux, le gabarit global, sa substitution par rubrique, les groupes, les champs de profil, les codes personnalisés et les packs de smileys. |
| Données | L’index et le tableau de bord comptent les sujets, messages et membres. Les sondages offrent jusqu’à six réponses et un vote par membre. Le calendrier accepte des événements datés. L’administration importe des sujets JSON/CSV et exporte la base en SQL, ou en JSON sous MongoDB. Le délestage déplace les discussions inactives en corbeille. L’archivage les rend accessibles en lecture seule. Les traitements en masse épargnent les sujets épinglés et importants. |

## Note d’accueil

Ouvrez **Administration**. Au centre du tableau de bord, entre **Activité du forum** et **Modération**, saisissez le texte dans **Note d’accueil**. Laissez **Afficher sur l’accueil pour tous les visiteurs** coché et cliquez sur **Enregistrer la note**. La note apparaît au-dessus des rubriques pour les invités et les membres. Pour la retirer tout en conservant le texte, décochez la case et enregistrez.

## Temps de génération et cache

Le pied de page indique la durée de génération en millisecondes. Sur le forum installé, **Génération serveur** mesure le traitement PHP de la requête principale jusqu’à la préparation de sa réponse. Dans l’aperçu autonome, **Génération locale** mesure le temps de préparation et d’affichage dans le navigateur.

Sur l’index et dans les catégories, **Cache alimenté** indique que le forum vient de calculer la liste des rubriques, leurs compteurs et les identifiants des derniers messages. **Cache réutilisé** indique qu’il a repris ces données. Le cache partagé expire après 60 secondes. Les publications, les déplacements de sujets et les modifications de structure invalident les données concernées dès la validation de l’opération. Le forum vérifie les permissions et les lectures personnelles à chaque requête.

Le pied de page de toutes les pages du forum, y compris les discussions, les profils, l’administration et la vue Lo-Fi, affiche la **dernière génération du cache** en millisecondes. Cette mesure concerne le calcul des catégories et des compteurs de l’index. Elle reste consultable après expiration du cache et s’actualise lors de sa reconstruction. Une première visite par un lien direct initialise la mesure.

## Rédiger un message

```text
[b]Texte en gras[/b] ou <strong>Texte en gras</strong>
[url=https://example.org]Lien[/url]
[quote]Une citation[/quote]
[code=js]const score = 42;[/code]
```

Le moteur reconstruit les balises typographiques autorisées, les listes et les liens HTTP/HTTPS. Le HTML admis est un sous-ensemble rédactionnel. Les attributs libres et les scripts sont exclus du rendu. Le surlignage colore mots-clés, nombres, chaînes et commentaires. La rédaction des sujets et des réponses commence en mode **Visuel**. La barre propose le gras, l’italique, le soulignement, le barré, les listes à puces ou numérotées, les citations, le code et les liens. **Lien** ou **Ctrl+K** ouvre les champs de libellé et d’adresse. **BBCode** affiche le texte source. **Aperçu** suit la saisie dans les deux modes. Le compteur inclut les balises dans la limite de 10 000 caractères.

Pour créer un BBCode, inscrivez par exemple `surligne=mark` dans **Personnalisation**, puis utilisez `[surligne]important[/surligne]`. Pour créer un pack de smileys, choisissez **Personnalisé** et saisissez une association par ligne, par exemple `:joie:=😄`.

## Activer les notifications par e-mail

Configurez un transport avant de demander une confirmation d’adresse. Dans `.env` pour Docker, ou dans l’environnement du processus PHP sur un hébergeur, renseignez les valeurs suivantes.

| Variable | Valeur |
| --- | --- |
| `RB_MAIL_FROM` | Expéditeur autorisé chez votre prestataire |
| `RB_SMTP_HOST` | Nom du relais SMTP |
| `RB_SMTP_MODE`, `RB_SMTP_PORT` | `starttls`, port 587 ou `tls`, port 465, selon le relais |
| `RB_SMTP_USER`, `RB_SMTP_PASSWORD` | Identifiants du relais s’il utilise AUTH PLAIN sur la connexion chiffrée |

Avec Docker, lancez `docker compose --profile mail up -d --build`. Le service de messagerie traite la file toutes les minutes. Sur un hébergement classique, programmez `php bin/mail.php` toutes les minutes. Si l’hébergeur a déjà configuré un transport pour `mail()`, laissez `RB_SMTP_HOST` vide et renseignez l’expéditeur.

Dans **Mes préférences**, entrez votre adresse, demandez les notifications, puis saisissez le code reçu. Le code expire au bout d’une heure. Le compteur de la file figure dans **Gestion des données**. Le journal du processus de messagerie signale les échecs de transport. Les messages ordinaires contiennent une invitation à consulter le forum, sans recopier une conversation privée. L’aperçu HTML conserve les essais dans l’onglet et n’envoie aucun e-mail.

## Antispam, flux et URL

Le filtre local attribue un score aux liens et aux termes interdits. Pour ajouter un service distant compatible, configurez **RB_SPAM_URL** avec une URL HTTPS. Le service reçoit un POST JSON `{"text":"…"}` pour les publications de rubriques publiques et renvoie `{"spam":true}` ou `{"spam":false}`. En cas d’indisponibilité, le filtre local continue de fonctionner. Les messages privés et les rubriques à accès restreint restent traités localement. Le contrôle IP utilise l’adresse du pair TCP vue par PHP. Derrière un proxy, configurez la restauration de l’IP du client sur le serveur web.

Définissez **RB_PUBLIC_URL** avec l’URL complète du forum pour les liens des flux. Les routes `sujet/42/titre-du-sujet` et `forum/3/le-cafe` utilisent la réécriture Apache incluse. Le lien `permalink.php?id=42` est également utilisable sans réécriture. La vue Lo-Fi du serveur fournit un index et des sujets paginés en HTML, utilisables sans JavaScript.

## Importer, archiver et exporter

Le format JSON attendu est `[{"title":"Titre du sujet","body":"Premier message"}]`. L’importateur CSV accepte l’en-tête `title,body`, les champs entre guillemets et les retours à la ligne dans un champ cité. Choisissez une rubrique puis importez au maximum 500 sujets par lot. Les sujets importés sont attribués à l’administrateur qui effectue l’opération. Ces importateurs lisent des formats d’échange génériques.

L’export SQL est réservé à l’administrateur. Il comprend les données privées du forum, les empreintes des mots de passe et les pièces jointes. Dans **Administration → Gestion des données**, choisissez **Exporter le SQL en ZIP**, puis décompressez l’archive datée et importez `vision-power-board.sql` dans une base MySQL vide. Le téléchargement SQL sans compression reste disponible. L’aperçu autonome propose une archive des données d’exemple. Pour exporter uniquement vos correspondances, utilisez **Messagerie → Export personnel**.

Sous MongoDB, le même écran propose **Exporter en JSON (ZIP)** : l’archive datée contient `manifest.json` et un fichier JSON par collection, avec les mêmes données privées. Elle se restaure avec `php bin/restore.php archive.zip` (voir INSTALLATION.md). `php bin/sql-to-mongo.php archive.zip` produit cette archive depuis un forum MySQL, MariaDB ou PostgreSQL pour le transférer vers MongoDB.

## Installer un plugin

Les manifestes sont des fichiers JSON déployés dans `plugins/`, à côté du dossier public. Les extensions fournies sont **rank** pour les rangs et **welcome** pour un message d’accueil. Activez un identifiant dans **Personnalisation**. Exemple de manifeste pour afficher une information sur l’index :

```json
{"id":"club","name":"Club du samedi","hook":"home","text":"Les inscriptions au club du samedi sont ouvertes."}
```

Un plugin serveur installé par l’exploitant peut déclarer `"event":"post.created"`. Le fichier `plugins/club.php` correspondant retourne une fonction recevant la connexion PDO et un tableau avec `post_id`, `topic_id` et `member_id`. Le forum l’appelle lors de la transaction de publication. Les fichiers PHP d’extension sont installés avec le projet sur le serveur.

## Modifier ou supprimer un message

Dans **Administration → Hiérarchie et permissions**, choisir une rubrique. Cocher « Autoriser les modérateurs à modifier les messages », « Autoriser les modérateurs à supprimer les messages » ou les deux, puis enregistrer. Ces droits sont désactivés par défaut pour les modérateurs. Un modérateur de rubrique agit dans les rubriques où il est nommé. Un administrateur dispose des deux commandes.

Au pied du message, **Modifier** ouvre l’éditeur avec le texte d’origine. Les pièces jointes et l’auteur sont conservés. **Supprimer** présente le message avant confirmation. La suppression du dernier message retire aussi le sujet. Chaque opération figure dans le journal d’administration.

