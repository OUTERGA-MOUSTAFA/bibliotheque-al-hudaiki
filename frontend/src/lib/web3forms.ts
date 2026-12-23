// Remise des messages de contact à la bibliothèque par Web3Forms (https://web3forms.com).
// Appelé seulement APRÈS la vérification du code e-mail par notre API, qui renvoie le message une fois.
// Web3Forms impose l'envoi depuis le navigateur (plan gratuit) : la clé d'accès est publique par
// conception (elle ne permet que d'envoyer un message à l'adresse de la bibliothèque).
const ACCESS_KEY = process.env.NEXT_PUBLIC_WEB3FORMS_ACCESS_KEY || '7f939ce9-fdca-4c73-a011-20179391615d';

export type MessageContact = { nom: string; email: string; sujet: string; message: string };

// true si Web3Forms a accepté le message. Un échec ne perd rien : le message reste dans /admin/contacts.
export async function envoyerAWeb3Forms(contact: MessageContact): Promise<boolean> {
  try {
    const reponse = await fetch('https://api.web3forms.com/submit', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        access_key: ACCESS_KEY,
        subject: `Bibliotique user: ${contact.sujet}`,
        from_name: 'Bibliothèque Al Hudaiki',
        name: contact.nom,
        email: contact.email, // Web3Forms s'en sert comme adresse de réponse
        message: contact.message,
        'Adresse e-mail': 'vérifiée par code',
      }),
    });
    const data = (await reponse.json().catch(() => null)) as { success?: boolean } | null;
    return reponse.ok && data?.success === true;
  } catch {
    return false;
  }
}
