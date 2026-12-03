# Service Rust (Laravel Rust) pour Railway — lecture seule : /api/books, /api/categories, /api/hero
# Railway → nouveau service depuis le même dépôt GitHub → Settings → Root Directory = rust-api

# 1. Frontend du squelette (Vite) : certains fichiers de public/build peuvent être attendus au démarrage
FROM node:22-bookworm-slim AS frontend
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
RUN npm run build

# 2. Compilation Rust (release)
FROM rust:1-bookworm AS build
WORKDIR /app
COPY . .
RUN cargo build --release \
    # Le binaire porte le nom du paquet ([package] name dans Cargo.toml)
    && NOM=$(sed -n 's/^name *= *"\(.*\)"/\1/p' Cargo.toml | head -1) \
    && cp "target/release/$NOM" /app/serveur

# 3. Image finale : petite, sans compilateur
FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /srv/app
COPY --from=build /app/serveur ./serveur
COPY --from=build /app/resources ./resources
COPY --from=frontend /app/public ./public
RUN mkdir -p storage && useradd --system app && chown -R app storage
USER app

ENV APP_ENV=production \
    APP_DEBUG=false \
    APP_BASE_PATH=/srv/app \
    SERVER_HOST=0.0.0.0

EXPOSE 8000
# Railway donne le port dans $PORT ; Laravel Rust lit SERVER_PORT
CMD ["sh", "-c", "SERVER_PORT=${PORT:-8000} exec ./serveur"]
