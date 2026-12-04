import type { NextRequest } from 'next/server';
import { defaultLocale, idLangFor, locales } from './i18n-config';

const known = (v: unknown): v is string => typeof v === 'string' && (locales as readonly string[]).includes(v);

/**
 * Langue du visiteur pour un appel d'API du navigateur. Dans l'ordre : la langue donnée par
 * l'appelant (`explicit`, ex. champ `locale` du corps) si elle est connue ; sinon celle de la page
 * d'où part l'appel (Referer : /{langue}/…) ; sinon le cookie NEXT_LOCALE ; sinon la langue par défaut.
 *
 * [04/12/2026] Sert à transmettre `id_lang` au pont sur les appels panier, compte et commande. Avant,
 * rien n'était transmis : tous les paniers et toutes les commandes étaient créés en français, et les
 * e-mails de confirmation partaient en français quel que soit le pays du client.
 */
export function requestLocale(req: NextRequest, explicit?: unknown): string {
  return detectLocale(req, explicit) ?? defaultLocale;
}

/** Comme requestLocale, mais `null` quand rien ne permet de connaître la langue (ni page, ni cookie). */
export function detectLocale(req: NextRequest, explicit?: unknown): string | null {
  if (known(explicit)) return explicit;
  const referer = req.headers.get('referer');
  if (referer) {
    try {
      const first = new URL(referer).pathname.split('/')[1];
      if (known(first)) return first;
    } catch {
      /* Referer illisible : on passe au cookie */
    }
  }
  const cookie = req.cookies.get('NEXT_LOCALE')?.value;
  return known(cookie) ? cookie : null;
}

/** `id_lang` PrestaShop correspondant (cf. requestLocale). */
export function requestIdLang(req: NextRequest, explicit?: unknown): number {
  return idLangFor(requestLocale(req, explicit));
}

/**
 * `id_lang` seulement si la langue est connue, sinon `null` : pour les appels qui ALIGNENT un panier
 * existant, on ne doit pas le repasser en français parce qu'un navigateur n'envoie ni Referer ni cookie.
 */
export function knownIdLang(req: NextRequest, explicit?: unknown): number | null {
  const locale = detectLocale(req, explicit);
  return locale ? idLangFor(locale) : null;
}
