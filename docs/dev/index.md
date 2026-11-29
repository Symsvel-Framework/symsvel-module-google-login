# GoogleLogin

Voir [ADR 0001](../adr/0001-google-login.md) pour le périmètre et les exigences de sécurité.

Premier lot : GoogleAuthorization produit state/nonce/PKCE et l'URL de consentement ; GoogleOidcClient échange le code en HTTPS sur l'endpoint Google fixé et délègue la validation cryptographique à GoogleSignatureVerifier (adaptateur officiel google/auth, cache PSR-6). GoogleIdentity valide les claims et distingue email vérifié et autorité effective. Tests unitaires sans réseau. Aucun endpoint ni inscription n'est encore raccordé : ne pas installer ce lot en production. Le stockage atomique du state et le binding navigateur doivent être implémentés avant d'exposer une route.

## Lot 2a : configuration et autorisations temporaires

Settings fournit les quatre paramètres, sous namespace google-login. Configuration lue par currentValues ; absence, secret invalide ou origine non admissible => désactivé. Empreinte HMAC de la configuration pour invalider les autorisations après changement des réglages. Migration et manifeste ajoutent symsvel_google_login_attempts. GoogleAttemptStore réserve au plus un départ par IP normalisée et fenêtre de 10 secondes ; state et preuve navigateur uniquement sous HMAC, nonce et vérificateur PKCE effacés dès la consommation atomique (avant réseau), durée 5 minutes, réutilisation impossible même en cas d'échec distant ; mode et compte doivent correspondre. Nettoyage opportuniste borné des lignes expirées ; aucun cron. Le démarrage d'une association doit être précédé du contrôle local du compte, non encore raccordé. Tests DBAL SQLite et configuration ; tests concurrents multi-DB, intégration Users/effacement et endpoints encore à faire. Dépendance Settings dev-dev temporaire jusqu'à la release compatible.
