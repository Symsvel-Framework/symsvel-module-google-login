import { generatedTranslation } from '#lib/i18n/generated-translations.js';

const fallback = {
  en: { continue: 'Continue with Google', connecting: 'Connecting…', failed: 'Google sign-in could not be completed. Start again.', back: 'Back to sign in', title: 'Google sign-in', confirm: 'Confirm your account', password: 'Current password', factor: 'Authenticator or recovery code (if enabled)', submit: 'Link Google account', linked: 'Google account linked.', profile: 'Back to profile', cancelled: 'Cancel' },
  fr: { continue: 'Continuer avec Google', connecting: 'Connexion…', failed: 'La connexion Google a échoué. Recommencez.', back: 'Retour à la connexion', title: 'Connexion Google', confirm: 'Confirmez votre compte', password: 'Mot de passe actuel', factor: 'Code authentificateur ou de secours (si activé)', submit: 'Associer le compte Google', linked: 'Compte Google associé.', profile: 'Retour au profil', cancelled: 'Annuler' }
};
type Key = keyof typeof fallback.en;
export function googleLabels(language: string) {
  const base = language.toLowerCase().split(/[-_]/)[0] === 'fr' ? fallback.fr : fallback.en;
  return Object.fromEntries(Object.entries(base).map(([key, value]) => [key,
    generatedTranslation(language, 'app.google-login.' + key) ?? value])) as Record<Key, string>;
}
