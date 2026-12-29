# Qualification locale Google Login (préparation, non publiée)

Cette fiche prépare les crash-tests du mainteneur. Elle ne constitue pas une autorisation de merge, de release, d'installation en production ou de publication dans Flex/Satis. Aucun CT réel n'a encore été exécuté. Utiliser un workspace jetable, des comptes de test et des secrets OAuth de test, jamais des données métier.

## Références de qualification

| Dépôt | Commit qualifié | QA |
|---|---|---|
| Google Login | d47988bff760e4aed9a52d80a09332e30d224797 | 46411190834 (6/6) |
| Auth | 4470541a092508162e12ee525d4226599306525e | 46395747581 |
| Settings | dae55b15855fd8cc63b802d58348eb0f3ef9cb8a | 46255400781 |
| TwoFactor | 21a53b0fbf192651b8d3ba22b5439861626ef998 | 46257625012 |
| App | d7969ca135a8252a3a7ae68cabb311a2801db539 | 46373081025 |
| Users | 1e680f63152db63ebe29b1de01b76b4f2eeb9e45 | 46282948196 |
| GDPR | da9cc767011b2957dd735c21560b46daa04074ea | 46244280662 |
| Tracking | 341ab184562177697205f68d00f1cefeca92113a | 46372461505 |
| Back | 185c4373f102fa707443b160aced84d9b2103251 | 46410605913 (4 jobs passed, Windows skipped on PR) |
| Tooling | 0a6076c446c57d6e4313791695239c0e75f0e4f3 | 46402324683 |

Ces SHA décrivent le socle de qualification et non un assemblage publié. Recontrôler les HEAD, les CI et les dépendances résolues avant le CT. Les PR existantes restent isolées. Les références et alias Composer temporaires ne doivent pas parvenir aux packages publiés.

## Préconditions bloquantes

- Bouton Google : utiliser la version actuelle de l'asset officiel, localement, sans SDK ni requête distante au rendu. Vérifier la conformité à [Google Identity Branding Guidelines](https://developers.google.com/identity/branding-guidelines), y compris texte localisé, logo et contraste ; comparer en thèmes et tailles d'écran réellement utilisés. Le logo et Google Sans Medium sont embarqués localement aux lots 5B.1/5B.2 ; la vérification visuelle réelle reste à faire. Vérifier également que la licence OFL est accessible dans le build.
- Préparer un assemblage de qualification isolé des références ci-dessus. Ne pas supposer que `symsvel require` peut déjà résoudre Google Login : recettes et Satis ne sont pas publiés. Le modèle Flex du module est corrigé mais garde son marqueur de ref.
- Registre global : les 45 versions vérifiées (dont les quatre Google et les quatre Facebook) sont intégrées sur Tooling dev via la PR #86, merge 0a6076c, QA verte. Recontrôler les collisions avant publication.
- Configurer un client OAuth Web de test dans Google Cloud, avec l'URI de retour exacte de l'App. Utiliser HTTPS sur un domaine admissible ou une origine loopback HTTP autorisée ; ne pas supposer qu'un domaine .local est accepté par Google.
- Vérifier que le serveur statique répond avec Referrer-Policy: no-referrer dès le premier chargement du callback. Ne pas journaliser les paramètres OAuth, les corps sensibles ni les secrets.

## Séquence de CT

Pour chaque scénario noter le résultat, le moteur SQL, les SHA réellement installés et, si nécessaire, le code de réponse ou l'erreur expurgée. Ne pas copier les tokens, cookies, codes OAuth, secrets TOTP ni mots de passe dans les comptes rendus.

| ID | Action | Résultat attendu |
|---|---|---|
| CT01 | Installer dans un nouveau projet App et exécuter Setup, puis installer le module par le parcours natif de qualification | Installation, migrations, recette, dictionnaires et build App cohérents ; fournisseur désactivé par défaut |
| CT02 | Tester le projet sans App, puis l'assemblage App | Aucun bouton BO ; aucun runtime Google ajouté au BO/Front ; absence de régression native |
| CT03 | Configurer le client de test et activer Google Login | Bouton localisé visible, aucune ressource Google chargée au repos ; callback exact, secret privé |
| CT04 | Se connecter avec un nouveau compte Gmail de test, puis recommencer avec le même sub | Un seul compte local, adresse vérifiée, session native ; aucun token Google conservé |
| CT05 | Essayer une adresse locale existante non liée, puis associer explicitement depuis le profil | Pas de fusion par email ; confirmation locale obligatoire ; connexion Google ultérieure possible |
| CT06 | Annuler le consentement Google, utiliser un mauvais onglet, rejouer le callback ou attendre son expiration | Aucune session ; aucun rejeu ; URL nettoyée et erreur générique |
| CT07 | Activer TwoFactor et tester enrôlement, TOTP et code de secours | Aucune session avant validation ; code de secours non réutilisable |
| CT08 | Désactiver/réactiver le fournisseur pendant une autorisation ou un challenge | Autorisation antérieure invalide ; sessions natives déjà émises inchangées |
| CT09 | Autoriser GDPR/Tracking puis ouvrir le callback après navigation | Aucun SDK de tracking sur le callback ; consentement conservé ; no-referrer HTTP |
| CT10 | Tester dissociation avec mot de passe erroné, facteur absent, puis confirmation valide, fournisseur désactivé | Refus des erreurs ; dissociation valide, révocation des sessions du seul compte concerné |
| CT11 | Créer un compte Google, définir un mot de passe via récupération native et tester la connexion locale | Moyen de connexion alternatif opérationnel avant dissociation |
| CT12 | Qualifier anonymisation et suppression sur comptes jetables avec préavis réellement confirmé et délai applicable | Aucune purge de compte avec session active ; effacement des associations et données de sécurité ; autres comptes intacts |
| CT13 | Tenter le retrait avec une association restante, puis avec fournisseur encore activé | Refus, restauration et intégrité des fichiers/BDD/receipts à vérifier |
| CT14 | Dissocier tous les comptes, désactiver le fournisseur, arrêter les écritures concurrentes puis retirer par la CLI | Migrations descendantes, fichiers, routes, traductions et builds cohérents ; connexion locale toujours disponible |
| CT15 | Réinstaller dans le même workspace | Pas de collision de recette/migration ni de résurrection d'association ou grant précédent |

La matrice CI a déjà exécuté les scénarios de services sur SQLite, PostgreSQL 16, MySQL 8.4 et MariaDB 11.4. Elle ne remplace pas les CT de l'installation, de l'HTTP réel, des courses concurrentes ni de la désinstallation via CLI. Le CT initial peut utiliser SQLite ; qualifier ensuite les moteurs réels selon la procédure native de projet.

## Clôture

Les résultats restent à renseigner. Ne déclarer le module prêt à publier qu'après correction de tout défaut, documentation finale, CI verte sur les références intégrées, CT mainteneur validés, suppression des alias et références temporaires et autorisation explicite de publication. Les catalogues Recipes/Satis sont sur main et n'ont pas été modifiés pendant ce chantier.

Lot 6A.1 / Native project resolution: le job `native-project-resolution` vérifie le graphe Composer natif et les références résolues sans installation. The solver job does not qualify an installed project or authorize publishing.

Lot 6B.1 / Native removal: la QA vérifie les sorties Doctrine et la récupération SQL avec le vrai exécuteur de retrait des migrations sur SQLite. Full Composer removal and installed-project CT remain mandatory.

Lot 6C.1 / Installed kernel: la qualification ajoute le kernel Back réel dans une fixture installée sans Flex ni scripts Composer, avec enregistrement explicite du bundle map natif et vérification des six routes Google. Full Flex/CLI installation and local CT remain mandatory.

Correctif 6C.1 / Kernel lifecycle: le contrôle du routeur et du shutdown utilise un kernel dédié ; `lint:container` est exécuté séparément via le vrai `bin/console`. Both commands must exit successfully; a route-success message alone is not sufficient.

Correctif 6C.1 bis / Composer authentication: les jobs PHP utilisent le token éphémère GitHub ; seul le plugin Symfony Runtime est autorisé dans le manifeste de qualification jetable pour produire le bootstrap du vrai `bin/console`. Flex reste désactivé. The exact authentication failure cause is not established; native lint must still pass.

Lot 6C.2 / Native migrated HTTP: la CI ajoute les migrations et Settings natifs dans le Back jetable, avec neuf requêtes kernel sans appel Google réel. Validation CI du nouveau lot requise. The test does not replace real Setup Wizard, OAuth or CLI CT.

Lot 6C.3 / Native App distribution: la fixture ajoute la distribution réelle des ressources App et des dictionnaires via Tooling, le contrôle des empreintes et de l'idempotence, puis le build statique. Native App distribution and build qualification do not replace full CLI or real OAuth CT.

Lot 6D.1 / Composer transaction refusal: les deux refus de retrait sont exercés par le runner natif avec checkpoint SQL et snapshots du workspace installé. Successful removal and full CLI/Flex CT remain separate.

Lot 6D.2 / Successful removal: qualification de la vraie transaction Composer après retrait de l'association de fixture, avec bundle map et auto-scripts adaptés au Back jetable sans Flex. Vérification du nettoyage et du build restant. Real unlink, reinstall and published CLI/Flex CT remain separate.

Correctif 6D.2 / Precache regression: la PR Back #54 invalide le cache Symfony généré avant boot, après rafraîchissement des inventaires. Référence isolée, QA Back verte (71 tests, 328 assertions ; Windows hors PR). Requalifier le retrait Google avec `APP_DEBUG=0`, sans nettoyage artificiel de cache dans la fixture. The full Google removal must pass on the pinned Back fix; Windows installation and actual CLI/Flex CT remain separate.

Lot 6D.3 / Native reinstall: le même workspace après retrait est réinstallé via le runner Composer, avec les contrôles de migrations, données, paramètres, traductions, HTTP et build. Live OAuth and published CLI/Flex CT remain mandatory.

Correctif 6D.3 / Repository priority: le dépôt VCS officiel nommé est préconfiguré derrière le path de qualification ; le test vérifie l'ordre avant require et conserve les contrôles du SHA, du symlink et des données après réinstallation. No change to native Tooling repository policy.

## Requalification sur dev / Integrated dev requalification

Les références historiques ci-dessus sont conservées comme historique de qualification, non comme instructions d'installation. Le nouveau job résout les dépendances intégrées `dev-dev`, vérifie les SHA dans le lock, et assemble Back/App/BO aux révisions intégrées. Les dictionnaires BO (cinq clés FR/EN) sont vérifiés en plus des 21 clés App ; le retrait et la réinstallation couvrent leurs fichiers et leur catalogue. Aucun CT réel ni publication n'est acquis par ce changement.

Historical feature references above are evidence only. The new job resolves integrated dev dependencies, checks lock revisions and qualifies App and BO dictionary lifecycle. Real CT and catalog publication remain open. Technical migration diagnostics are English under accepted Back ADR 0012; interface text remains FR/EN.

FR/EN : la QA intégrée 46470155931 est verte (6/6) au commit `107896fad7cf9b6ca44733cb6282d6a4240d4627`. Les diagnostics anglais de retrait sont contrôlés, conformément à l'ADR 0012 ; vérifier leur restitution et le rollback dans le CT CLI. / Integrated QA passed at the recorded commit. Verify the English technical refusal diagnostics and rollback during the CLI CT.

## Régression du CT réel / Real CT regression

FR : inscription Google réelle Choralys réussie le 1er décembre après ajout ciblé de phpseclib v3. Refaire installation vierge sans dépendance manuelle, inscription directe, reconnexion, association/dissociation et contrôles FR/EN. Le test cryptographique réel complète les doubles de transport.

EN: real Google registration passed on Choralys on December 1 after targeted phpseclib v3 installation. Repeat on a clean install without manual dependencies, direct signup, sign-in, link/unlink and FR/EN checks. Real cryptographic verification complements transport doubles.

FR : qualifier avec Users dev 9ba8652a600fd54a28310b6213a62bb33b5c5d52. Sur inscription Google vierge, le panneau Sécurité doit proposer la définition du premier mot de passe sans ancien mot de passe ni déconnexion préalable. Vérifier réception et usage unique du lien, révocation, connexion locale et dissociation ; aucune suppression du compte.

EN: qualify with the Users dev revision above. A fresh Google signup must offer first-password setup in Security without an old password or prior logout. Check receipt and single-use of the link, revocation, local sign-in and unlink without account deletion.

FR : le scénario DBAL de récupération vérifie également le hash persisté et vide la carte d'identité ORM entre la récupération et la nouvelle connexion, comme entre deux requêtes HTTP. Aucun changement de garde d'authentification.

EN: the recovery scenario checks the persisted hash and clears the ORM identity map between reset and subsequent login, modelling separate HTTP requests. Authentication guards remain unchanged.

## Requalification du socle dev / Dev baseline requalification (2026-12-29)

FR : les références ci-dessous remplacent les anciennes références de qualification dans la CI et la fixture Composer, sans changer les contrats OAuth ni le code métier. Les anciennes références de ce guide restent des preuves historiques, pas des instructions pour un nouvel assemblage. Les nouveaux SHA sont des cibles à qualifier : attendre la CI de ce module et des dépendances, puis les CT locaux. Aucune publication Flex/Satis ni activation en production.

EN: the references below replace the previous CI and Composer fixture pins without changing OAuth contracts or runtime code. Older references in this guide are historical evidence, not instructions for a new assembly. These SHAs are qualification targets: wait for the module and dependency CI, then local crash tests. No Flex/Satis publication or production activation.

| Dépôt / Repository | SHA cible / Target SHA |
|---|---|
| symsvel-back | `40d874c81d0f2683333d9b4dce25294816709631` |
| symsvel-app | `9fca5a6be1145ada0982c87830f3f1cf6d0628a0` |
| symsvel-bo | `df802b61f9dfd52ddb7127a835be4484d779507a` |
| symsvel-module-users | `544a3058f7fcb680346267b260ad469207978d88` |
| symsvel-module-documents | `7f8bf91bf8411a60dc1fa656af266868aefd2e85` |
| symsvel-module-gdpr | `4b3a803f23f8a8b397284b9d79e71564b4f89f9f` |
| symsvel-module-tracking | `9ab92ec03844c56e1ed37bfa9d68d926a40552bb` |
| symsvel-module-mails | `fb52679c4ebddce06001eae4c80cebd28af76e41` |
| symsvel-module-auth | `1a7da018e4834f587a13f7b4afc0157b0a2b8dc3` |
| symsvel-module-settings | `f157a6227cbe0da942124cd087d20da57e2a0988` |
| symsvel-module-two-factor | `2f4bcaac0179262a1417ef03dd2b9e39928affce` |
| symsvel-tooling | `47982a56dd2b2490621876a6f0d8d7085f74377d` |

FR : les transactions de qualification (refus, retrait, réinstallation) s'exécutent désormais sous `APP_ENV=dev` sur le même fichier SQLite jetable explicitement configuré ; les scénarios HTTP restent sous `APP_ENV=test`. Tooling refuse les checkpoints hors `dev` avant toute mutation. La fixture respecte ce contrat, sans assouplissement de la garde ni des assertions de rollback.

EN: qualification transactions (refusal, removal, reinstall) now run under `APP_ENV=dev` on the same explicitly configured disposable SQLite file; HTTP scenarios still run under `APP_ENV=test`. Tooling rejects checkpoints outside `dev` before mutation. The fixture follows that contract without weakening the guard or rollback assertions.
