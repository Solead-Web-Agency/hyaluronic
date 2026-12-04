import { getTranslations } from 'next-intl/server';

// Mentions réglementaires d'une fiche produit (CE, classe, bloc « dispositif médical »).
//
// [04/12/2026] Ces textes sont préparés ICI, côté serveur, et envoyés à la fiche déjà rédigés,
// uniquement quand ils s'affichent. Ils vivent dans l'espace de traduction « regulatory », que la mise
// en page retire du dictionnaire envoyé au navigateur (app/[locale]/layout.tsx). Avant, ils passaient
// par l'espace « product » : ils se retrouvaient dans le code source de TOUTES les pages, même sur une
// fiche qui n'affiche aucune mention (demande du client : leur relecteur cherche dans tout le code).
// Ne jamais lire « regulatory » avec useTranslations() dans un composant client : il n'y est pas.

// Mentions JUSTIFIÉES renvoyées par le pont pour une référence (modules/hfmstorefront/lib/compliance.php).
// Pas de champ EUDAMED : toute mention EUDAMED a été retirée du site (note du client du 04/12/2026, v2).
export type ProductCompliance = {
  ce: { notified_body?: string } | null;
  device_class: string | null;
  injectable: boolean | null;
};

// Textes prêts à afficher. Chaque champ est null quand la mention n'est pas justifiée.
export type ProductRegulatory = {
  /** Ligne « Marquage » de la fiche technique : seulement si le marquage CE est justifié. */
  marking: { label: string; value: string } | null;
  /** « CE · classe X · conforme MDR 2017/745 » : marquage CE justifié ET classe connue. */
  ceLine: string | null;
  /** Bloc « dispositif médical » : seulement si la classe est renseignée. */
  device: { title: string; text: string; ce: string | null } | null;
};

const DEVICE_CLASSES = ['I', 'IIa', 'IIb', 'III'];

/** Lit le champ `compliance` du pont sans rien supposer : tout ce qui est absent ou mal formé vaut « non justifié ». */
export function readCompliance(raw: unknown): ProductCompliance | null {
  if (!raw || typeof raw !== 'object') return null;
  const r = raw as Record<string, unknown>;
  const ce = r.ce && typeof r.ce === 'object' ? (r.ce as Record<string, unknown>) : null;
  return {
    ce: ce ? { notified_body: typeof ce.notified_body === 'string' ? ce.notified_body : undefined } : null,
    device_class: typeof r.device_class === 'string' && DEVICE_CLASSES.includes(r.device_class) ? r.device_class : null,
    injectable: typeof r.injectable === 'boolean' ? r.injectable : null,
  };
}

/**
 * Textes réglementaires d'une fiche, ou null s'il n'y a rien à afficher (aucun texte ne part alors).
 *  - « usage professionnel » et « réservé aux professionnels de santé » : seulement si le produit est soumis à RPPS ;
 *  - phrases sur l'injection : seulement pour un produit injectable ;
 *  - paragraphe sur le marquage CE : seulement si ce marquage est justifié.
 */
export async function regulatoryTexts(raw: unknown, rppsRequired: boolean): Promise<ProductRegulatory | null> {
  const compliance = readCompliance(raw);
  if (!compliance || (!compliance.ce && !compliance.device_class)) return null;

  const t = await getTranslations('regulatory');
  const deviceClass = compliance.device_class;
  const body = compliance.ce?.notified_body?.trim();

  return {
    marking: compliance.ce ? { label: t('specMarking'), value: body ? `CE ${body}` : 'CE' } : null,
    ceLine: compliance.ce && deviceClass ? t('comp1', { deviceClass }) : null,
    device: deviceClass
      ? {
          title: rppsRequired ? t('medDeviceTitle') : t('medDeviceTitle').split(' · ')[0],
          text: [
            t('medDeviceP1'),
            rppsRequired ? t('medDeviceReserved') : '',
            compliance.injectable === true ? t('medDeviceInjection') : '',
          ].filter(Boolean).join(' '),
          ce: compliance.ce ? t('medDeviceP2') : null,
        }
      : null,
  };
}
