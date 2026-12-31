# Changements

## 1.13.0 – 2026-12-31

- **Textes BX Info.** Nouvelle « Origine du texte » pour les chroniques : *Sources + DeepSeek* (comme avant) ou *BX Info*. Avec *BX Info* :
  - le texte validé par la rédaction dans BX Info est lu tel quel, sans sources ni DeepSeek (la clé DeepSeek n'est pas nécessaire) ;
  - le plugin demande chaque minute le texte valable de chaque chronique et le produit dès qu'il est validé ou revalidé ; il vérifie juste avant la publication que le texte n'a pas changé ;
  - sans texte valable (expiré, modifié, plus validé), la chronique est retirée de sa playlist ; si BX Info ne répond plus, la version en place reste jusqu'à l'expiration de son texte ;
  - l'historique indique « Texte BX Info, validé par … ».
- **Services IA › BX Info** : adresse et jeton d'accès (créé dans BX Info, lecture seule), bouton « Vérifier ». Le jeton n'est jamais renvoyé au navigateur ni exporté.
- Import d'une sauvegarde : une chronique *BX Info* est importée désactivée si la station n'a pas d'adresse et de jeton BX Info.

## 1.12.0 – 2026-12-30

- **Français de Belgique** (désactivé par défaut, dans « Consignes générales »). Pour les interventions et les chroniques :
  - DeepSeek reçoit la consigne d'écrire les nombres en toutes lettres avec septante et nonante (et déjeuner, dîner, souper).
  - Juste avant la voix, les nombres restés en chiffres (heures, dates, prix, températures, pourcentages, années, ordinaux) sont écrits en toutes lettres à la belge, et les « soixante-dix » ou « quatre-vingt-dix » restants corrigés.
  - Inclus dans la sauvegarde (réglages généraux).

## 1.11.0 – 2026-12-30

- **Dictionnaire de prononciation** (Services IA › Prononciation). Chaque mot ou expression est remplacé par sa prononciation écrite « comme ça se dit » juste avant la lecture par la voix, pour ElevenLabs comme pour Voxtral, dans les interventions et les chroniques. Le texte écrit garde le vrai mot.
  - Mots entiers uniquement, expressions longues d'abord, option « Majuscules » pour distinguer par exemple un sigle d'un nom.
  - Bouton « Écouter » avec la voix d'un animateur, recherche et pages quand la liste s'allonge.
  - Inclus dans la sauvegarde (réglages généraux).

## 1.10.0 – 2026-12-27

- **Mode économie** (désactivé par défaut, dans « Services IA »). Les animateurs se mettent en pause quand personne n'écoute vraiment : aucun appel à DeepSeek ni au service de voix.
  - Ne comptent pas : les robots (repérés par AzuraCast ou par leur identifiant), les adresses internes, les adresses et lecteurs à ignorer listés dans les réglages, les connexions plus courtes que l'écoute minimale.
  - Réglages : nombre minimum d'auditeurs réels, écoute minimale, délai avant la pause.
  - Pendant la pause, les morceaux restent comptés : l'intervention prévue passe dès le retour d'un auditeur. Les chroniques ne sont pas concernées.
  - L'état du mode est affiché en haut de la page. Le mode fait partie de la sauvegarde (réglages généraux).

## 1.9.0 – 2026-12-19

- **Sauvegarde de la configuration.** Nouvelle section « Sauvegarde » :
  - **Exporter** télécharge un fichier avec les animateurs (voix, prompts, programmation), les chroniques (sources, texte, voix, programmation), les consignes générales et les modèles des services. Jamais les clés API, le fond musical, les réglages de son, les playlists, les jingles, la bibliothèque ou l'historique.
  - **Importer** affiche le contenu du fichier et les avertissements pour la station, puis importe les éléments cochés. Pour un élément qui existe déjà : remplacer ou ajouter comme nouveau. Fonctionne aussi d'une station ou d'une installation à l'autre.
  - L'import passe par les mêmes vérifications qu'un enregistrement normal ; la configuration d'avant l'import est gardée et peut être rétablie (« Annuler cet import »).

## 1.8.1 – 2026-11-24

- **Un prompt imposé est réservé à ses heures.** Un prompt imposé à une heure fixe n'est plus jamais tiré au hasard, ni entre deux morceaux ni aux autres heures fixes, quel que soit son usage. Sa fiche dans l'onglet « Prompts » indique où il est imposé.
- Ses clips ne vont pas dans la bibliothèque, et les clips qu'il y avait déjà ajoutés ne sont plus réutilisés ailleurs.
- L'enregistrement est refusé si tous les prompts actifs d'un animateur sont imposés : il en faut au moins un pour les autres interventions.

## 1.8.0 – 2026-11-24

- **Prompts imposés à une heure fixe.** Dans l'onglet « Tranches horaires » d'un animateur, « + Imposer un prompt » associe une heure fixe de la tranche, des jours (aucun coché = tous les jours de la tranche) et un prompt. À cette heure-là, ces jours-là, l'animateur utilise toujours ce prompt ; les autres heures fixes tirent un prompt au hasard, comme avant. L'historique indique « (imposé) » à côté du nom du prompt.
- Les nouveaux prompts reçoivent leur identifiant dès leur création, pour pouvoir être imposés avant l'enregistrement.

## 1.7.0 – 2026-11-23

- **Durée de validité des chroniques.** Nouveau réglage « Retirer de la playlist après (heures) » dans l'onglet de publication d'une chronique. Si aucune nouvelle version n'a remplacé la version diffusée dans ce délai (génération en échec, crédits épuisés, source sans nouveauté, serveur arrêté…), elle est retirée de la playlist et des passages déjà prévus dans la file d'attente. Un horoscope de la veille ne repasse donc plus. Le fichier reste dans les médias ; l'historique indique le retrait (statut « Retirée »). 0 = jamais (valeur par défaut, comme avant).
- **Messages dans le style d'AzuraCast.** Les confirmations et les erreurs s'affichent en notification en haut à droite, en vert ou en rouge, et se ferment seules : après 4 secondes pour une confirmation, 10 secondes pour une erreur (pause tant que la souris est dessus).

## 1.6.0 – 2026-11-22

- **Historique paginé.** 25, 50 ou 100 lignes par page, avec la navigation en haut et en bas du tableau. Tout l'historique conservé est accessible, et plus seulement les 200 dernières lignes. Le filtre Interventions / Chroniques s'applique à l'ensemble de l'historique.
- **Bibliothèque paginée.** 20 clips par page pour chaque animateur.
- **Page plus légère.** L'actualisation automatique ne recharge plus que la page d'historique affichée (et une seule ligne quand l'historique n'est pas ouvert), au lieu de 200 lignes toutes les quelques secondes.

## 1.5.1 – 2026-11-20

- **Titre suivant annoncé après un jingle.** Quand une intervention tombe juste avant un jingle, le morceau d'après n'est pas encore choisi par AzuraCast. Le plugin l'attendait 2 minutes au plus, alors qu'avec une file d'attente de 5 éléments AzuraCast le choisit plutôt 3 à 4 minutes plus tard : l'animateur ne l'annonçait donc pas. Il l'attend maintenant jusqu'à 45 secondes avant la diffusion de l'intervention (15 minutes au plus). Avec une file d'attente AutoDJ de 5 éléments ou plus, le titre suivant est annoncé.
- L'interface signale qu'une file d'attente de 4 éléments ne permet pas d'annoncer le titre suivant après un jingle, si un animateur actif l'utilise dans ses textes.

## 1.5.0 – 2026-11-18

- **Mistral Voxtral, un second service de voix.** Chaque animateur, et chaque chronique à voix propre, choisit maintenant entre ElevenLabs et Voxtral.
  - **Clé Mistral** par station, dans « Services IA », avec un bouton « Vérifier ». Le plugin peut être activé avec Voxtral seul, sans compte ElevenLabs.
  - **Voix Mistral** prêtes à l'emploi (les quatre voix françaises sont proposées) ou voix enregistrées dans Mistral AI Studio (bouton « Charger les voix »).
  - **Voix clonée depuis un fichier des médias** : un extrait (début et durée réglables) est envoyé avec chaque demande, rien n'est stocké chez Mistral.
  - **Expressivité** réglable et bouton **« Écouter un essai »** pour choisir une voix avant d'enregistrer.
  - **Écriture radio** adaptée : balises `[emotion=…]` et `[pace=…]` comprises par Voxtral ; les indications de style ElevenLabs sont converties ou retirées.
  - **Textes longs** (chroniques) lus en plusieurs parties, assemblées automatiquement.
  - **Suivi** : caractères envoyés à Voxtral ce mois-ci et le mois précédent, avec une estimation haute du coût.
- La bibliothèque distingue les voix des deux services : un animateur qui change de service ne rediffuse pas les clips de son ancienne voix.

## 1.4.1 – 2026-11-18

- **Chroniques : fond musical et son propres à chaque chronique.**
  - Le fond musical se choisit parmi les fichiers des médias (recherche par nom) au lieu d'une playlist.
  - Chaque chronique a ses propres réglages : baisse sous la voix, volume du fond, musique seule avant et après, fondus, transition, départ au hasard, normalisation et qualité mp3. Ils sont indépendants de ceux des interventions.
  - Le fond n'est jamais répété en boucle. S'il est plus court que la chronique, il s'arrête en fondu et la voix continue seule, et la fiche de la chronique le signale.

## 1.4.0 – 2026-11-18

- **Chroniques** : infos, agenda, météo, horoscope… autant que vous voulez par station.
  - **Sources** : adresses web, flux RSS/Atom (articles des dernières X heures) ou météo Open-Meteo par ville, avec un bouton « Tester les sources ».
  - **Écriture** : DeepSeek écrit uniquement à partir des sources, sans rien inventer. Si les sources sont illisibles ou vides, rien n'est publié.
  - **Voix** : celle d'un animateur ou une voix propre (compte ElevenLabs, Voice ID et réglages).
  - **Mixage** : fond musical (celui de la station ou une playlist au choix), jingles d'ouverture et de fermeture pris dans la médiathèque.
  - **Enregistrement** dans les médias de la station, local ou S3, dans un dossier créé automatiquement (`Chroniques/<nom>/` par défaut), avec un titre et un artiste.
  - **Playlist** : la nouvelle version est ajoutée à la playlist choisie et la précédente en est retirée.
  - **Nettoyage** : suppression des anciennes versions après X jours, jamais de la plus récente.
  - **Génération** planifiée (jours et heures) ou manuelle (« Générer maintenant »), suivie dans l'historique (sources lues, texte, écoute, fichier créé).
- **Nouvelle organisation de la page** : Interventions, Chroniques, Services IA (commun), Historique (avec un filtre).
- Les chroniques ne comptent pas dans la limite quotidienne des interventions.

## 1.3.2 – 2026-11-18

- **« Masquer l'intervention des métadonnées »** (anciennement « Ne pas changer le titre affiché ») fonctionne vraiment. Le titre et l'artiste ne sont plus transmis à Liquidsoap, en plus du mode jingle :
  - le serveur de stream garde les métadonnées du morceau précédent ;
  - AzuraCast ne crée pas de ligne d'historique, donc l'API Now Playing et les widgets continuent d'afficher le morceau précédent.

  L'intervention n'apparaît pas, même grisée, dans l'historique d'AzuraCast : seuls les fichiers de la médiathèque peuvent l'être. Elle reste dans l'historique du plugin. Les clips ne contiennent plus d'étiquettes ID3 titre/artiste : ces informations passent uniquement par Liquidsoap.
- **Clip coupé après l'intro : vraie correction.** L'indication utilisée en 1.3.1 pour désactiver l'AutoCue était filtrée par AzuraCast, qui n'accepte qu'une liste précise d'indications. Le plugin fournit maintenant lui-même le calage du clip avec les indications autorisées (`azuracast_autocue`, début, fin, fondus) : Liquidsoap n'analyse plus le clip. Le morceau suivant démarre au moment où le fond musical du clip commence son fondu de sortie.
- « Diffuser maintenant » utilise les mêmes indications.

## 1.3.1 – 2026-11-17

- **Interventions parfois remplacées par un silence.** Deux causes, corrigées :
  - la génération immédiate en arrière-plan ne démarrait jamais : le plugin cherchait la console AzuraCast à l'ancien emplacement (`bin/console` au lieu de `backend/bin/console`). Seule la tâche de synchronisation, une fois par minute, générait les clips, souvent trop tard ;
  - avec une file d'attente AutoDJ courte et des jingles de quelques secondes, l'intervention était placée trop peu de temps avant sa diffusion. Le plugin vérifie maintenant qu'il reste au moins 45 secondes pour la générer, sinon il la reporte au moment suivant (une heure fixe reste valable 15 minutes). L'interface signale une file d'attente AutoDJ de moins de 4 éléments.
- **Clip coupé après le début du fond musical.** L'AutoCue de Liquidsoap analysait le clip et prenait la partie voix, plus calme que l'intro musicale, pour sa fin : le morceau suivant démarrait trop tôt. L'AutoCue est désactivé pour les interventions, qui ont déjà leurs propres fondus et leur niveau.
- **Place des interventions « entre deux morceaux ».** Elles arrivent juste après le Nᵉ morceau, donc avant le jingle avec une programmation musique / jingle / musique, comme les heures fixes.
- **`{titre_precedent}`, `{titre_suivant}` et les artistes ignorent les jingles.** Quand l'intervention précède un jingle, le morceau qui suit ce jingle est cherché dans la file d'attente au moment de la génération.
- Liquidsoap peut attendre un clip encore en cours de génération jusqu'à 8 secondes au lieu de 6.

## 1.3.0 – 2026-11-17

- **Jusqu'à 5 comptes ElevenLabs par station**, chacun avec un nom et sa clé API.
  - Chaque animateur choisit son compte dans sa fiche, à côté du Voice ID. La voix doit appartenir à ce compte, et la vérification se fait avec sa clé.
  - À la mise à jour, la clé existante devient automatiquement « Compte 1 », et tous les animateurs y restent rattachés.
  - Un compte utilisé par un animateur ne peut pas être retiré.
- **Suivi des crédits ElevenLabs.** Le plugin lit les crédits de chaque compte par l'API ElevenLabs, ce qui ne consomme aucun crédit, toutes les 10 minutes et après chaque intervention générée.
  - Pour chaque compte, dans « Services IA » : barre de progression, crédits utilisés et restants, date de remise à zéro, offre.
  - Estimation de la date d'épuisement au rythme actuel, quand elle tombe avant la remise à zéro.
  - Résumé dans l'en-tête de la page, avec un seuil d'alerte réglable (500 crédits par défaut).
  - Un compte épuisé (ou dont les crédits restants ne suffisent pas pour le texte) n'est plus appelé : l'intervention passe par la bibliothèque si le secours est activé, sinon elle est annulée proprement.
- L'historique indique le compte ElevenLabs utilisé pour chaque intervention.

## 1.2.0 – 2026-11-16

- **Eleven v4** ajouté à la liste des modèles de voix et recommandé. C'est le modèle par défaut des nouvelles stations. Sur une station existante, choisissez-le dans « Services IA ».
- **Écriture radio**, option activée par défaut dans « Consignes générales ». DeepSeek reçoit des règles d'écriture pour l'oreille :
  - syntaxe orale ;
  - idées reliées par des virgules, des tirets ou des points de suspension plutôt qu'une série de phrases fermées par un point ;
  - exclamations et questions.

  Ces règles s'adaptent au modèle de voix :
  - avec Eleven v4 et v3 : une ou deux indications de jeu en anglais entre crochets (`[warmly]`, `[chuckles]`…) ;
  - avec les autres modèles : une ou deux pauses `<break time="…" />`.
- Nettoyage du texte adapté au modèle :
  - avec v3 et v4, 3 indications de jeu au maximum, et aucune balise `<break>`, que ces modèles ne comprennent pas ;
  - avec les autres modèles, 2 pauses au maximum, de 0,2 à 3 secondes, et plus aucune indication entre crochets ;
  - les autres balises sont retirées dans tous les cas.
- La typographie française (espace avant « ! » et « ? ») est conservée dans les textes.

## 1.1.0 – 2026-11-16

- **Bibliothèque de clips réutilisables**, pour réduire les appels à DeepSeek et à ElevenLabs avec le temps :
  - case « Intemporel » sur les prompts : un tel prompt ne peut pas utiliser de variable liée au moment ou aux morceaux, et DeepSeek reçoit une consigne en ce sens ;
  - les voix obtenues avec ces prompts sont gardées par animateur, après une vérification automatique du texte (heure, jour, « bonjour », « ce soir », « morceau suivant »… sont refusés) ;
  - réutilisation progressive : à partir d'une taille minimale, une part croissante des interventions « entre deux morceaux » reprend une voix de la bibliothèque sur un nouveau fond musical, sans appel aux API ;
  - le clip le moins récemment diffusé passe en premier ; on règle le délai avant rediffusion, le nombre maximal de diffusions et la taille maximale ;
  - secours en cas de panne ou de limite quotidienne atteinte ;
  - nouvel onglet « Bibliothèque » : écoute et suppression des clips, suppression des clips enregistrés avec une ancienne voix.
- Les clips réutilisés ne comptent pas dans la limite quotidienne. L'en-tête de la page indique aussi combien de clips ont été réutilisés aujourd'hui.
- Historique : badges « Réutilisée » et « + bibliothèque », avec une note explicative.
- Un nouvel animateur reçoit un troisième prompt d'exemple, intemporel : « Ambiance (réutilisable) ».

## 1.0.1 – 2026-11-16

- Correction : avec d'autres plugins présents dans le menu sous « Médias » (Show Downloader, Sweepers…), les pages des plugins restaient vides dans Chrome. Les entrées de menu s'échangeaient leur place sans arrêt, ce qui bloquait la page. Une entrée déjà placée parmi celles des plugins n'est plus jamais déplacée, et son état « actif » est mis à jour sans la recréer.

## 1.0.0 – 2026-11-14

Première version.

- Plusieurs animateurs virtuels par station, chacun avec :
  - une voix ElevenLabs et ses propres réglages ;
  - une personnalité ;
  - ses prompts ;
  - ses tranches horaires ;
  - éventuellement sa propre playlist de fonds musicaux.
- Interventions toutes les N chansons et/ou à heures fixes, placées dans la file d'attente de l'AutoDJ.
- Textes écrits par DeepSeek. Une clé API par station, modèle et créativité réglables.
- Voix ElevenLabs. Une clé API par station, modèle et code langue réglables.
- Mixage ffmpeg sur un fond musical tiré d'une playlist. On règle :
  - la baisse sous la voix (dB) ;
  - la musique seule avant et après la voix ;
  - les fondus ;
  - la normalisation LUFS.
- Limite quotidienne réglable et désactivable.
- Test, aperçu du prompt, diffusion immédiate et historique avec écoute.
- Scripts d'installation, de mise à jour et de désinstallation. Ils restent compatibles avec les autres plugins.
