<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Courrier extends Model
{
    protected $fillable = [
        'reference', 'dossier_id', 'redacteur_id',
        'destinataire', 'adresse', 'objet',
        'type', 'statut', 'contenu', 'chemin_fichier', 'envoye_at', 'transmis_par',
        'est_requis', 'est_signe_cachete', 'signe_cachete_at', 'signe_cachete_par_id',
    ];

    protected function casts(): array
    {
        return [
            'envoye_at'         => 'datetime',
            'est_requis'        => 'boolean',
            'est_signe_cachete' => 'boolean',
            'signe_cachete_at'  => 'datetime',
        ];
    }

    /**
     * Prochain numéro « COU-2026-0001 », ou « TEST-COU-2026-0001 » pour un dossier de test. Le plus
     * grand numéro et non le nombre de courriers : en supprimer un redonnait un numéro déjà pris.
     */
    public static function prochaineReference(?Dossier $dossier = null): string
    {
        $debut = ($dossier?->est_test ? 'TEST-' : '') . 'COU-' . now()->year . '-';
        $rang  = 1 + (int) self::where('reference', 'like', "{$debut}%")->pluck('reference')
            ->map(fn (string $r) => (int) substr($r, strlen($debut)))->max();

        return sprintf('%s%04d', $debut, $rang);
    }

    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    public function redacteur()
    {
        return $this->belongsTo(User::class, 'redacteur_id');
    }

    public function signeCachetePar()
    {
        return $this->belongsTo(User::class, 'signe_cachete_par_id');
    }

    /**
     * Bornes de la date de transmission, servies à l'écran **et** appliquées par la validation :
     * ni future, ni antérieure à la création du courrier — une lettre ne part pas avant d'exister.
     * Même parti que Dossier::bornesDateSignature() (retour R09).
     *
     * @return array{min: string, max: string}
     */
    public function bornesDateEnvoi(): array
    {
        return [
            'min' => ($this->created_at ?? now())->toDateString(),
            'max' => now()->toDateString(),
        ];
    }

    public function estEnvoye(): bool
    {
        return $this->statut === 'envoye';
    }

    public function scopeBrouillon($query)
    {
        return $query->where('statut', 'brouillon');
    }

    public function scopeEnvoye($query)
    {
        return $query->where('statut', 'envoye');
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            'transmission' => 'Lettre de transmission',
            'convocation'  => 'Convocation',
            'relance'      => 'Relance',
            'divers'       => 'Divers',
            default        => $this->type,
        };
    }
}
