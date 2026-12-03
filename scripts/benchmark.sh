#!/usr/bin/env bash
# Compare l'API PHP et le service Rust sur les mêmes routes de lecture.
# Outil : oha (installer une fois : « winget install hatoo.oha » sous Windows, ou « cargo install oha »)
#
# Utilisation (Git Bash) :
#   ./scripts/benchmark.sh https://bibliotheque-al-hudaiki-production.up.railway.app https://ADRESSE-DU-SERVICE-RUST.up.railway.app
#
# Options : DUREE=30s CONNEXIONS=50 ./scripts/benchmark.sh ...
# Ne lancez pas ceci aux heures où les lecteurs utilisent le site : c'est une vraie charge.
set -euo pipefail

PHP_URL="${1:?Adresse de l API PHP manquante}"
RUST_URL="${2:?Adresse du service Rust manquante}"
DUREE="${DUREE:-20s}"
CONNEXIONS="${CONNEXIONS:-20}"

ROUTES=(
  "/api/categories"
  "/api/hero"
  "/api/books?per_page=12"
  "/api/books?q=a&tri=populaire&per_page=12"
)

command -v oha >/dev/null || { echo "oha introuvable : winget install hatoo.oha (ou cargo install oha)"; exit 1; }

# Réponse JSON sans les adresses de pagination (elles contiennent le nom du serveur)
normaliser() {
  python3 -c '
import json, sys
d = json.load(sys.stdin)
if isinstance(d, dict):
    for k in ("first_page_url", "last_page_url", "next_page_url", "prev_page_url", "path", "links"):
        d.pop(k, None)
print(json.dumps(d, sort_keys=True))'
}

echo "== 1. Les deux services renvoient-ils la même chose ? =="
for route in "${ROUTES[@]}"; do
  a=$(curl -fsS -H "Accept-Language: ar" "$PHP_URL$route" | normaliser)
  b=$(curl -fsS -H "Accept-Language: ar" "$RUST_URL$route" | normaliser)
  if [ "$a" = "$b" ]; then echo "  OK        $route"; else echo "  DIFFÉRENT $route"; fi
done

echo
echo "== 2. Charge : $CONNEXIONS connexions pendant $DUREE par route =="
for route in "${ROUTES[@]}"; do
  for pile in PHP Rust; do
    base="$PHP_URL"
    if [ "$pile" = "Rust" ]; then base="$RUST_URL"; fi
    echo
    echo "---------- $pile  $route ----------"
    oha -z "$DUREE" -c "$CONNEXIONS" --no-tui -H "Accept-Language: ar" "$base$route" \
      | grep -E "Success rate|Requests/sec|Slowest|Fastest|Average|50(\.00)?% in|99(\.00)?% in|\[[0-9]{3}\]"
  done
done
