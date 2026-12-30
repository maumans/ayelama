<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentVersion extends Model
{
    /** Ancien document de remplacement, faute de modèle : on n'en produit plus depuis le 2026-12-30. */
    public const SOURCE_VIERGE = 'vierge';

    /** Version que l'on a fait revenir (2026-12-30) : un choix de l'étude, donc jamais refaite d'office. */
    public const SOURCE_RESTAUREE = 'restauree';

    /** La même, quand le fichier revenu avait été produit par l'application : personne ne l'a repris. */
    public const SOURCE_GENERE_RESTAURE = 'genere_restaure';

    protected $fillable = [
        'document_fichier_id', 'numero', 'chemin_fichier',
        'nom_original', 'mime_type', 'taille_octets', 'hash_sha256',
        'source', 'cree_par_id', 'champs_vides',
        // Les réponses du questionnaire à l'entrée de cette version — voir App\Support\EmpreinteDonnees.
        'empreinte_donnees',
    ];

    protected function casts(): array
    {
        return [
            'taille_octets' => 'integer',
            // Balises que l'acte produit a laissées vides — voir App\Support\ChampsVides.
            'champs_vides'  => 'array',
            'empreinte_donnees' => 'array',
        ];
    }

    /** Texte sorti de l'application, que personne n'a retouché. */
    public function estTexteDeLApplication(): bool
    {
        return in_array($this->source, ['genere', self::SOURCE_VIERGE, self::SOURCE_GENERE_RESTAURE], true);
    }

    /** Une version que l'étude a voulue : déposée, ou rappelée. L'application ne la remplace jamais seule. */
    public function estDeposee(): bool
    {
        return ! in_array($this->source, ['genere', self::SOURCE_VIERGE], true);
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
