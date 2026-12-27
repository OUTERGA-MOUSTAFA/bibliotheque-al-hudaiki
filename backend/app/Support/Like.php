<?php

namespace App\Support;

// Motif « contient » pour whereLike (ILIKE) : les jokers % et _ tapés par l'utilisateur sont pris à la
// lettre. Sans cela, chercher « % » ou « _ » renvoyait tout le catalogue, et un motif comme « %_%_%_ »
// forçait PostgreSQL à un travail inutile sur chaque ligne.
class Like
{
    public static function contient(string $texte): string
    {
        return '%' . self::echapper($texte) . '%';
    }

    public static function echapper(string $texte): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $texte);
    }
}
