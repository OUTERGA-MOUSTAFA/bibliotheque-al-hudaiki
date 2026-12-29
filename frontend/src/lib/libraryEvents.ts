'use client';

import { useEffect, useEffectEvent } from 'react';

// Quand l'assistant a fait une action (livre ajouté, demande approuvée…), les pages ouvertes à côté du chat
// se rechargent d'elles-mêmes : le livre ajouté par l'agent apparaît tout de suite en haut de la liste,
// sans recharger la page. Les actions sont celles des cartes « action_done » renvoyées par l'API.
const EVENEMENT = 'hudaiki:donnees-modifiees';

type Modification = { actions: string[] };

export function annoncerModifications(actions: string[]) {
  if (actions.length === 0 || typeof window === 'undefined') return;
  window.dispatchEvent(new CustomEvent<Modification>(EVENEMENT, { detail: { actions } }));
}

// `concernees` : les actions qui changent les données de cette page (toutes si absent)
export function useApresActionAssistant(recharger: (actions: string[]) => void, concernees?: readonly string[]) {
  const surModification = useEffectEvent((actions: string[]) => {
    if (!concernees || actions.some((a) => concernees.includes(a))) recharger(actions);
  });

  useEffect(() => {
    const ecoute = (e: Event) => surModification((e as CustomEvent<Modification>).detail.actions);
    window.addEventListener(EVENEMENT, ecoute);
    return () => window.removeEventListener(EVENEMENT, ecoute);
  }, []);
}
