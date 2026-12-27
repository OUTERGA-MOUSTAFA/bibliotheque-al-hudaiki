# Workflow de l'assistant Hudaigy

Généré par `php artisan ai:graph` à partir du code (App\Services\Ai\Orchestrateur::graphe).

```mermaid
flowchart TD
    debut([Message]) --> memoire
    memoire["Mémoire de la conversation"]
    analyse["Routeur : intention, langue, livre nommé"]
    agent["Choix de l'agent (Admin / User) et de ses outils"]
    hooks_avant["Hooks avant : faits vérifiés en base"]
    confirmation["Le serveur exécute l'action confirmée"]
    prechargement["Le serveur lit les données (sans le modèle)"]
    rag["RAG : livres pertinents (pgvector + mots-clés)"]
    reponse["Modèle + outils (hook après chaque outil)"]
    hooks_apres["Hooks après : la réponse est vérifiée et corrigée"]
    enregistrer["Enregistrement (mémoire, cartes)"]
    memoire --> analyse
    analyse --> agent
    agent --> hooks_avant
    hooks_avant -->|oui à une action en attente| confirmation
    hooks_avant -->|lecture simple| prechargement
    hooks_avant -->|recherche de livres| rag
    hooks_avant -->|autre| reponse
    confirmation --> reponse
    prechargement --> reponse
    rag --> reponse
    reponse -->|réponse obtenue| hooks_apres
    reponse -->|réponse vide| enregistrer
    hooks_apres --> enregistrer
    enregistrer --> fin([Réponse])
```
