// Fonctionnalités activables par variable d'environnement (Vercel → Settings → Environment Variables).
// Les NEXT_PUBLIC_* sont figées au build : redéployer après un changement.

// CIN et numéro Massar : masqués tant que la commune n'a pas donné son autorisation.
// À activer en même temps que FEATURE_IDENTITY_FIELDS=true côté backend.
export const IDENTITY_FIELDS = process.env.NEXT_PUBLIC_FEATURE_IDENTITY_FIELDS === 'true';
