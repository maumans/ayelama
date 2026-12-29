<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentVersion extends Model
{
    /** Document produit à la place d'un modèle absent ou illisible : ce n'est pas un acte. */
    public const SOURCE_VIERGE = 'vierge';

    protected $fillable = [
        'document_fichier_id', 'numero', 'chemin_fichier',
        'nom_original', 'mime_type', 'taille_octets', 'hash_sha256',
        'source', 'cree_par_id', 'champs_vides',
    ];

    protected function casts(): array
    {
        return [
            'taille_octets' => 'integer',
            // Balises que l'acte produit a laissées vides — voir App\Support\ChampsVides.
            'champs_vides'  => 'array',
        ];
    }

    public function documentFichier()
    {
        return $this->belongsTo(DocumentFichier::class);
    }

    public function creePar()
    {
        return $this->belongsTo(User::class, 'cree_par_id');
    }
}
