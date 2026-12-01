'use client';

import { useEffect, useState } from 'react';

// Pays du visiteur (code ISO à 2 lettres), d'après son adresse IP (/api/geo). '' tant qu'il n'est pas
// connu ou s'il est introuvable. Une seule requête par page : la réponse est partagée entre composants.
// Sert aux mentions « produit réservé » : « RPPS » en France, « numéro de médecin » dans les pays
// cochés sur le produit, mention neutre ailleurs (jamais « RPPS » hors de France).
let pending: Promise<string> | null = null;

function load(): Promise<string> {
  if (!pending) {
    const force = new URLSearchParams(window.location.search).get('country');
    pending = fetch(`/api/geo${force ? `?country=${encodeURIComponent(force)}` : ''}`)
      .then((r) => r.json())
      .then((d) => (typeof d?.country === 'string' ? d.country.toUpperCase().slice(0, 2) : ''))
      .catch(() => '');
  }
  return pending;
}

export function useVisitorCountry(): string {
  const [country, setCountry] = useState('');
  useEffect(() => {
    let cancelled = false;
    load().then((c) => {
      if (!cancelled) setCountry(c);
    });
    return () => {
      cancelled = true;
    };
  }, []);
  return country;
}
