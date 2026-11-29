# Connexion Google (en cours de développement)

Dans Settings > Google Login : activation désactivée par défaut, identifiant client et secret OAuth (secret privé chiffré), autorisation d'inscription activée par défaut. Aucun paramètre ne bloque l'installation. Le callback exact dérive de l'origine App configurée par Setup et vaut `<origine App>/google-login/callback`. En production HTTPS est obligatoire ; en développement HTTP n'est accepté que sur localhost/loopback. Google Cloud peut imposer d'autres restrictions de domaine. Aucun accès BO ni aucun SDK Google chargé pour les utilisateurs qui ne choisissent pas la connexion Google.

Ce lot n'expose encore aucune route. Ne pas activer avant intégration complète, CI et CT. Ne jamais transmettre le secret client dans une capture, un log ou une demande de support.

Les nouvelles inscriptions Google seront limitées aux adresses vérifiées pour lesquelles Google est autorité de messagerie (Gmail ou Workspace). Si l'adresse existe déjà, l'utilisateur doit d'abord prouver le contrôle de son compte SymSvel ; aucune fusion automatique. Une suppression ou anonymisation effacera l'association. Avant de désinstaller Google Login, le contrôle des moyens de connexion alternatifs doit être validé ; la désinstallation n'est pas encore prise en charge fonctionnellement.
