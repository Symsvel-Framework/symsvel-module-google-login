# Connexion Google (en cours de développement)

Dans Settings > Google Login : activation désactivée par défaut, identifiant client et secret OAuth (secret privé chiffré), autorisation d'inscription activée par défaut. Aucun paramètre ne bloque l'installation. Le callback exact dérive de l'origine App configurée par Setup et vaut `<origine App>/google-login/callback`. En production HTTPS est obligatoire ; en développement HTTP n'est accepté que sur localhost/loopback. Google Cloud peut imposer d'autres restrictions de domaine. Aucun accès BO ni aucun SDK Google chargé pour les utilisateurs qui ne choisissent pas la connexion Google.

Ce lot n'expose encore aucune route. Ne pas activer avant intégration complète, CI et CT. Ne jamais transmettre le secret client dans une capture, un log ou une demande de support.

Les nouvelles inscriptions Google seront limitées aux adresses vérifiées pour lesquelles Google est autorité de messagerie (Gmail ou Workspace). Si l'adresse existe déjà, l'utilisateur doit d'abord prouver le contrôle de son compte SymSvel ; aucune fusion automatique. Une suppression ou anonymisation effacera l'association. Avant de désinstaller Google Login, le contrôle des moyens de connexion alternatifs doit être validé ; la désinstallation n'est pas encore prise en charge fonctionnellement.

Modifier un réglage Google Login invalide les autorisations de connexion temporaires antérieures, même si vous rétablissez ensuite la configuration initiale. Les sessions SymSvel déjà ouvertes suivent leur cycle de vie natif ; elles ne sont pas automatiquement fermées par cette opération.

Le serveur statique App doit envoyer `Referrer-Policy: no-referrer` dès la réponse HTTP de `/google-login/callback`. Apache : activer mod_headers et autoriser les directives FileInfo ; Nginx/CDN : appliquer une règle équivalente en préservant les autres en-têtes de sécurité (voir la documentation App). Ne pas journaliser code/state ni charger de traceur sur ce callback. Tracking refuse cette route même après nettoyage des paramètres. Vérifier les en-têtes sur le véritable déploiement avant activation.
