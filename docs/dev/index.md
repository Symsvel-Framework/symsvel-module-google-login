# GoogleLogin

Voir [ADR 0001](../adr/0001-google-login.md) pour le périmètre et les exigences de sécurité.

Premier lot : GoogleAuthorization produit state/nonce/PKCE et l'URL de consentement ; GoogleOidcClient échange le code en HTTPS sur l'endpoint Google fixé et délègue la validation cryptographique à GoogleSignatureVerifier (adaptateur officiel google/auth, cache PSR-6). GoogleIdentity valide les claims et distingue email vérifié et autorité effective. Tests unitaires sans réseau. Aucun endpoint ni inscription n'est encore raccordé : ne pas installer ce lot en production. Le stockage atomique du state et le binding navigateur doivent être implémentés avant d'exposer une route.
