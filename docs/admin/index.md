# Connexion Google (en cours de développement)

Dans Settings > Google Login : activation désactivée par défaut, identifiant client et secret OAuth (secret privé chiffré), autorisation d'inscription activée par défaut. Aucun paramètre ne bloque l'installation. Le callback exact dérive de l'origine App configurée par Setup et vaut `<origine App>/google-login/callback`. En production HTTPS est obligatoire ; en développement HTTP n'est accepté que sur localhost/loopback. Google Cloud peut imposer d'autres restrictions de domaine. Aucun accès BO ni aucun SDK Google chargé pour les utilisateurs qui ne choisissent pas la connexion Google.

Les routes de connexion et de profil sont implémentées sur la branche de qualification, mais le module n'est pas encore publié. Ne pas activer en production avant intégration complète, CI et CT. Ne jamais transmettre le secret client dans une capture, un log ou une demande de support.

Les nouvelles inscriptions Google seront limitées aux adresses vérifiées pour lesquelles Google est autorité de messagerie (Gmail ou Workspace). Si l'adresse existe déjà, l'utilisateur doit d'abord prouver le contrôle de son compte SymSvel ; aucune fusion automatique. Une suppression ou anonymisation effacera l'association. Avant de désinstaller Google Login, tous les comptes liés doivent avoir été dissociés via leur profil, après confirmation du mot de passe local et du facteur applicable. Les comptes inscrits avec Google doivent d'abord définir un mot de passe via la récupération native. Ne jamais effacer les associations en SQL pour contourner cette sécurité.

Modifier un réglage Google Login invalide les autorisations de connexion temporaires antérieures, même si vous rétablissez ensuite la configuration initiale. Les sessions SymSvel déjà ouvertes suivent leur cycle de vie natif ; elles ne sont pas automatiquement fermées par cette opération.

Le serveur statique App doit envoyer `Referrer-Policy: no-referrer` dès la réponse HTTP de `/google-login/callback`. Apache : activer mod_headers et autoriser les directives FileInfo ; Nginx/CDN : appliquer une règle équivalente en préservant les autres en-têtes de sécurité (voir la documentation App). Ne pas journaliser code/state ni charger de traceur sur ce callback. Tracking refuse cette route même après nettoyage des paramètres. Vérifier les en-têtes sur le véritable déploiement avant activation.

## Désinstallation (qualification en cours)

Prévenir les utilisateurs, leur permettre de définir un mot de passe et de dissocier Google depuis leur profil. Lorsque toutes les associations ont disparu, désactiver Google Login dans Settings. Arrêter les écritures API/BO et workers pour la maintenance, puis utiliser uniquement la commande native de retrait SymSvel. Le garde de migration bloque le retrait si une association subsiste, même sur un compte désactivé, ou si Google Login est encore activé. Ne pas contourner le garde par Composer direct, modification des tables ou migration manuelle. Le retrait réel doit être validé au CT avant mise en production.

Le bouton utilise un logo Google issu des ressources officielles embarquées dans le build App. Aucun SDK Google ni appel à une police distante au chargement. Google Sans Medium est embarquée dans le module sous licence OFL 1.1, sans installation de police sur les postes. Vérifier le rendu visuel sur les postes de qualification avant publication.

## Métadonnées bilingues / Bilingual metadata

L'accordéon Google et ses quatre paramètres utilisent le dictionnaire natif BO FR/EN, avec repli anglais. Aucun écran de connexion Google n'est installé dans le BO. Les valeurs et secrets restent gérés par Settings.

The Google accordion and all four setting labels use native FR/EN BO dictionaries with English fallback. No Google login screen or runtime is installed in BO. Settings still owns values and secrets.

### Diagnostics de retrait / Removal diagnostics

Les diagnostics techniques CLI/Doctrine sont en anglais (ADR 0012 du socle). `unlink all Google accounts` signifie que des comptes restent associés : les dissocier par le profil natif. `disable Google Login` signifie que le fournisseur est encore actif : le désactiver dans Paramètres. Ne jamais contourner un refus ; vérifier la restauration avant toute nouvelle tentative.

Technical CLI/Doctrine diagnostics are English under foundation ADR 0012. `unlink all Google accounts` means associations remain and must be removed through the native profile. `disable Google Login` means the provider is still enabled and must be disabled in Settings. Never bypass a refusal; verify restoration before retrying.
