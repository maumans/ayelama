<?php

namespace App\Models;

use App\Enums\MoyenPaiement;
use Illuminate\Database\Eloquent\Model;

/**
 * Un versement du **prix de vente** (module Vente, lot 5).
 *
 * Ni un paiement (ce que le client règle à l'étude, sur une facture), ni un décaissement (ce que
 * l'étude verse à un organisme) : l'argent va au vendeur, et n'entre dans aucun total de l'étude.
 */
class VersementPrix extends Model
{
    protected $table = 'versements_prix';

    public const NATURES = ['Acompte', 'Solde'];

    protected $fillable = [
        'dossier_id', 'nature', 'montant', 'date_versement', 'moyen', 'cheque_numero', 'banque',
        'beneficiaire', 'notes', 'quittance_id', 'enregistre_par_id',
    ];

    protected function casts(): array
    {
        return [
            'montant'        => 'decimal:2',
            'date_versement' => 'date',
            'moyen'          => MoyenPaiement::class,
        ];
    }

    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    public function quittance()
    {
        return $this->belongsTo(DocumentFichier::class, 'quittance_id');
    }

    public function enregistrePar()
    {
        return $this->belongsTo(User::class, 'enregistre_par_id');
    }

    /** @return array<string, mixed> */
    public function versArray(): array
    {
        return [
            'id'            => $this->id,
            'nature'        => $this->nature,
            'montant'       => (float) $this->montant,
            'date'          => $this->date_versement?->format('d/m/Y'),
            'date_iso'      => $this->date_versement?->toDateString(),
            'moyen'         => $this->moyen?->value,
            'moyenLabel'    => $this->moyen?->label(),
            'cheque_numero' => $this->cheque_numero,
            'banque'        => $this->banque,
            'beneficiaire'  => $this->beneficiaire,
            'notes'         => $this->notes,
            'quittance'     => $this->quittance?->nom,
            'enregistrePar' => $this->enregistrePar?->name,
        ];
    }
}
