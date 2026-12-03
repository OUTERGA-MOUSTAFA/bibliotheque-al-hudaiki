// Service de lecture en Rust (Laravel Rust, beta) — à côté de l'API PHP, pour comparer les performances.
//
// Reprend, en lecture seule, trois routes publiques de backend/routes/api.php :
//   GET /api/books        (BookController@index : filtres, tri, pagination)
//   GET /api/categories   (CategoryController@index : catégories actives + nombre de livres)
//   GET /api/hero         (HeroController@show : réglages + diapositives actives)
// Mêmes filtres, même langue (?locale=ar ou en-tête Accept-Language), même forme de JSON.
//
// Choix : PostgreSQL construit lui-même le JSON (json_build_object) en UNE requête par route.
// Moins d'allers-retours avec la base = la plus grosse partie du gain, en Rust comme en PHP.

use laravel::db;
use laravel::prelude::*;
use serde_json::{Value, json};

pub fn routes(route: &mut Router) {
    route.get("/books", livres);
    route.get("/categories", categories);
    route.get("/hero", hero);
}

// ───────────────────────── /api/books ─────────────────────────

#[laravel::query]
pub struct FiltresLivres {
    q: Option<String>,
    categorie: Option<String>,
    langue: Option<String>,
    statut: Option<String>,
    disponible: Option<String>,
    tri: Option<String>,
    page: Option<i64>,
    per_page: Option<i64>,
    locale: Option<String>,
}

pub async fn livres(Query(f): Query<FiltresLivres>, request: Request) -> laravel::Result<Json<Value>> {
    let lang = langue_requete(&f.locale, &request);

    // Mêmes bornes que BookController::perPage() : 12 par défaut, entre 1 et 50
    let par_page: i64 = f.per_page.filter(|n| *n != 0).unwrap_or(12).clamp(1, 50);
    let page: i64 = f.page.unwrap_or(1).max(1);
    let decalage: i64 = (page - 1) * par_page;

    // Mêmes règles que BookController::texte() : texte coupé, vide = filtre ignoré
    let motif: Option<String> = texte(&f.q, 100).map(|s| format!("%{s}%"));
    let categorie: Option<i64> = texte(&f.categorie, 10).map(|s| entier_php(&s));
    let langue_livre: Option<String> = texte(&f.langue, 5);
    let statut: Option<String> = f.statut.filter(|s| s == "disponible" || s == "emprunte");
    let disponible: Option<String> = f.disponible.filter(|s| s == "true" || s == "false");
    let tri: String = f.tri.unwrap_or_default();

    let brut: String = db::query!(
        r#"
        WITH filtre AS (
            SELECT b.*
            FROM books b
            WHERE b.deleted_at IS NULL
              AND b.statut <> 'archive'
              AND ({statut}::text IS NULL OR b.statut = {statut})
              AND ({motif}::text IS NULL OR b.titre ILIKE {motif} OR b.resume ILIKE {motif} OR b.description ILIKE {motif})
              AND ({categorie}::bigint IS NULL OR b.categorie_id = {categorie})
              AND ({langue_livre}::text IS NULL OR b.langue = {langue_livre})
              AND ({disponible}::text IS NULL
                   OR ({disponible} = 'true' AND b.stock > 0)
                   OR ({disponible} = 'false' AND b.stock <= 0))
        ),
        classe AS (
            SELECT f.*, row_number() OVER (
                ORDER BY
                    CASE WHEN {tri} = 'populaire' THEN f.nb_emprunts END DESC NULLS LAST,
                    CASE WHEN {tri} = 'alpha' THEN f.titre END ASC,
                    f.created_at DESC, f.id DESC
            ) AS rang
            FROM filtre f
        )
        SELECT json_build_object(
            'total', (SELECT count(*) FROM filtre),
            'data', COALESCE((
                SELECT json_agg(
                    (to_jsonb(c) - 'rang' - 'note_moyenne' - 'created_at' - 'updated_at' - 'deleted_at')
                    || jsonb_build_object(
                        'note_moyenne', c.note_moyenne::float8,
                        'created_at', to_char(c.created_at, 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"'),
                        'updated_at', to_char(c.updated_at, 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"'),
                        'deleted_at', NULL::text,
                        'categorie', (
                            SELECT (to_jsonb(cat) - 'created_at' - 'updated_at') || jsonb_build_object(
                                'nom', CASE WHEN {lang} = 'ar'
                                    THEN COALESCE(NULLIF(cat.nom_ar, ''), NULLIF(cat.nom_fr, ''), cat.nom)
                                    ELSE COALESCE(NULLIF(cat.nom_fr, ''), NULLIF(cat.nom_ar, ''), cat.nom) END,
                                'description', CASE WHEN {lang} = 'ar'
                                    THEN COALESCE(NULLIF(cat.description_ar, ''), NULLIF(cat.description_fr, ''), cat.description)
                                    ELSE COALESCE(NULLIF(cat.description_fr, ''), NULLIF(cat.description_ar, ''), cat.description) END,
                                'created_at', to_char(cat.created_at, 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"'),
                                'updated_at', to_char(cat.updated_at, 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')
                            )
                            FROM categories cat
                            WHERE cat.id = c.categorie_id
                        )
                    )
                    ORDER BY c.rang
                )
                FROM classe c
                WHERE c.rang > {decalage} AND c.rang <= {decalage} + {par_page}
            ), '[]'::json)
        )::text
        "#
    )
    .scalar::<String>()
    .await?
    .unwrap_or_default();

    let resultat: Value = serde_json::from_str(&brut).unwrap_or(Value::Null);
    let total: i64 = resultat["total"].as_i64().unwrap_or(0);
    let data: Value = resultat.get("data").cloned().unwrap_or_else(|| json!([]));
    let nb: i64 = data.as_array().map_or(0, |a| a.len() as i64);

    // Même enveloppe que le paginate() de Laravel PHP
    let derniere: i64 = ((total + par_page - 1) / par_page).max(1);
    let chemin = format!("{}/api/books", app_url());
    let url = |p: i64| format!("{chemin}?page={p}");

    Ok(Json(json!({
        "current_page": page,
        "data": data,
        "first_page_url": url(1),
        "from": if nb > 0 { json!(decalage + 1) } else { Value::Null },
        "last_page": derniere,
        "last_page_url": url(derniere),
        "next_page_url": if page < derniere { json!(url(page + 1)) } else { Value::Null },
        "path": chemin,
        "per_page": par_page,
        "prev_page_url": if page > 1 { json!(url(page - 1)) } else { Value::Null },
        "to": if nb > 0 { json!(decalage + nb) } else { Value::Null },
        "total": total,
    })))
}

// ───────────────────────── /api/categories ─────────────────────────

#[laravel::query]
pub struct ParamsLangue {
    locale: Option<String>,
}

pub async fn categories(Query(p): Query<ParamsLangue>, request: Request) -> laravel::Result<Json<Value>> {
    let lang = langue_requete(&p.locale, &request);

    let brut: String = db::query!(
        r#"
        SELECT COALESCE(json_agg(s.ligne ORDER BY s.cle_tri), '[]'::json)::text
        FROM (
            SELECT
                (to_jsonb(cat) - 'created_at' - 'updated_at') || jsonb_build_object(
                    'nom', CASE WHEN {lang} = 'ar'
                        THEN COALESCE(NULLIF(cat.nom_ar, ''), NULLIF(cat.nom_fr, ''), cat.nom)
                        ELSE COALESCE(NULLIF(cat.nom_fr, ''), NULLIF(cat.nom_ar, ''), cat.nom) END,
                    'description', CASE WHEN {lang} = 'ar'
                        THEN COALESCE(NULLIF(cat.description_ar, ''), NULLIF(cat.description_fr, ''), cat.description)
                        ELSE COALESCE(NULLIF(cat.description_fr, ''), NULLIF(cat.description_ar, ''), cat.description) END,
                    'created_at', to_char(cat.created_at, 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"'),
                    'updated_at', to_char(cat.updated_at, 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"'),
                    'books_count', (
                        SELECT count(*) FROM books b
                        WHERE b.categorie_id = cat.id AND b.deleted_at IS NULL AND b.statut <> 'archive'
                    )
                ) AS ligne,
                CASE WHEN {lang} = 'ar'
                    THEN COALESCE(cat.nom_ar, cat.nom_fr, cat.nom)
                    ELSE COALESCE(cat.nom_fr, cat.nom_ar, cat.nom) END AS cle_tri
            FROM categories cat
            WHERE cat.statut = 'actif'
        ) s
        "#
    )
    .scalar::<String>()
    .await?
    .unwrap_or_default();

    Ok(Json(serde_json::from_str(&brut).unwrap_or_else(|_| json!([]))))
}

// ───────────────────────── /api/hero ─────────────────────────

pub async fn hero(Query(p): Query<ParamsLangue>, request: Request) -> laravel::Result<Json<Value>> {
    let lang = langue_requete(&p.locale, &request);

    let brut: String = db::query!(
        r#"
        SELECT json_build_object(
            'reglages',
                jsonb_build_object('modele', 'classique', 'defilement', 6, 'afficher_stats', true)
                || COALESCE((
                    SELECT CASE WHEN jsonb_typeof(s.valeur::jsonb) = 'object' THEN s.valeur::jsonb END
                    FROM site_settings s WHERE s.cle = 'hero'
                ), jsonb_build_object()),
            'slides', COALESCE((
                SELECT json_agg(json_build_object(
                    'id', h.id,
                    'image', h.image,
                    'lien', h.lien,
                    'badge', CASE WHEN {lang} = 'ar'
                        THEN COALESCE(CASE WHEN btrim(h.badge_ar) <> '' THEN h.badge_ar END, CASE WHEN btrim(h.badge_fr) <> '' THEN h.badge_fr END)
                        ELSE COALESCE(CASE WHEN btrim(h.badge_fr) <> '' THEN h.badge_fr END, CASE WHEN btrim(h.badge_ar) <> '' THEN h.badge_ar END) END,
                    'titre', CASE WHEN {lang} = 'ar'
                        THEN COALESCE(CASE WHEN btrim(h.titre_ar) <> '' THEN h.titre_ar END, CASE WHEN btrim(h.titre_fr) <> '' THEN h.titre_fr END)
                        ELSE COALESCE(CASE WHEN btrim(h.titre_fr) <> '' THEN h.titre_fr END, CASE WHEN btrim(h.titre_ar) <> '' THEN h.titre_ar END) END,
                    'sous_titre', CASE WHEN {lang} = 'ar'
                        THEN COALESCE(CASE WHEN btrim(h.sous_titre_ar) <> '' THEN h.sous_titre_ar END, CASE WHEN btrim(h.sous_titre_fr) <> '' THEN h.sous_titre_fr END)
                        ELSE COALESCE(CASE WHEN btrim(h.sous_titre_fr) <> '' THEN h.sous_titre_fr END, CASE WHEN btrim(h.sous_titre_ar) <> '' THEN h.sous_titre_ar END) END,
                    'bouton', CASE WHEN {lang} = 'ar'
                        THEN COALESCE(CASE WHEN btrim(h.bouton_ar) <> '' THEN h.bouton_ar END, CASE WHEN btrim(h.bouton_fr) <> '' THEN h.bouton_fr END)
                        ELSE COALESCE(CASE WHEN btrim(h.bouton_fr) <> '' THEN h.bouton_fr END, CASE WHEN btrim(h.bouton_ar) <> '' THEN h.bouton_ar END) END
                ) ORDER BY h.ordre, h.id)
                FROM hero_slides h
                WHERE h.actif
            ), '[]'::json)
        )::text
        "#
    )
    .scalar::<String>()
    .await?
    .unwrap_or_default();

    Ok(Json(serde_json::from_str(&brut).unwrap_or(Value::Null)))
}

// ───────────────────────── Aides ─────────────────────────

// Comme SetLocaleFromHeader : ?locale=fr|ar d'abord, puis Accept-Language, sinon français
fn langue_requete(locale: &Option<String>, request: &Request) -> String {
    if let Some(l) = locale.as_deref() {
        if l == "fr" || l == "ar" {
            return l.to_owned();
        }
    }
    if let Some(entete) = request.header("accept-language") {
        for partie in entete.split(',') {
            let code = partie.split(';').next().unwrap_or("").trim().to_ascii_lowercase();
            if code.starts_with("ar") {
                return "ar".to_owned();
            }
            if code.starts_with("fr") {
                return "fr".to_owned();
            }
        }
    }
    "fr".to_owned()
}

// Texte d'un paramètre : espaces retirés, coupé à `max` caractères, None si vide
fn texte(valeur: &Option<String>, max: usize) -> Option<String> {
    valeur
        .as_deref()
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(|s| s.chars().take(max).collect())
}

// Comme (int) en PHP : chiffres du début (« 3abc » → 3), sinon 0
fn entier_php(s: &str) -> i64 {
    let s = s.trim_start();
    let (signe, reste) = match s.strip_prefix('-') {
        Some(r) => (-1, r),
        None => (1, s.strip_prefix('+').unwrap_or(s)),
    };
    let chiffres: String = reste.chars().take_while(|c| c.is_ascii_digit()).collect();
    chiffres.parse::<i64>().map(|n| signe * n).unwrap_or(0)
}

fn app_url() -> String {
    std::env::var("APP_URL").unwrap_or_default().trim_end_matches('/').to_owned()
}
