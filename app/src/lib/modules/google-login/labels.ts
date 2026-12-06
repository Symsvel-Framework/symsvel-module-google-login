import { generatedTranslation } from '#lib/i18n/generated-translations.js';
import en from '#lib/translations/google-login/en.js';
import fr from '#lib/translations/google-login/fr.js';

type Key = keyof typeof en;

export function googleLabels(language: string): Record<Key, string> {
  const base: Record<Key, string> = language.toLowerCase().split(/[-_]/)[0] === 'fr' ? fr : en;
  return Object.fromEntries(Object.entries(base).map(([key, value]) => [
    key, generatedTranslation(language, 'app.google-login.' + key) ?? value
  ])) as Record<Key, string>;
}
