<?php

namespace App\Concerns;

use App\Support\DocumentsOrphelins;

/**
 * Un propriétaire de documents qui naît ne reprend pas ceux d'un prédécesseur au même numéro
 * (décision #188, `DocumentsOrphelins::protegerNouveauProprietaire()`).
 *
 * Porté par les quatre modèles de `DocumentsOrphelins::PROPRIETAIRES` : un cinquième propriétaire
 * de documents doit l'utiliser aussi.
 */
trait NHeritePasDeDocuments
{
    public static function bootNHeritePasDeDocuments(): void
    {
        static::created(fn ($proprietaire) => DocumentsOrphelins::protegerNouveauProprietaire($proprietaire));
    }
}
