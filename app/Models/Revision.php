<?php

namespace App\Models;

use App\Enums\StatutRevision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Revision extends Model
{
    protected $fillable = [
        'dossier_id', 'reviseur_id', 'statut',
        'commentaire', 'valide_at', 'renvoye_at',
    ];

    protected function casts(): array
    {
        return [
            'statut'     => StatutRevision::class,
            'valide_at'  => 'datetime',
            'renvoye_at' => 'datetime',
        ];
    }

    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    public function reviseur()
    {
        return $this->belongsTo(User::class, 'reviseur_id');
    }

    public function points()
    {
        return $this->hasMany(RevisionPoint::class);
    }

    // Calculs
    /**
     * Points dont le document existe toujours sur le dossier — un document supprimé
     * ou régénéré laisse un RevisionPoint orphelin en base (voir DocumentController::
     * destroy()/regenerer() pour le nettoyage à la source) ; on l'exclut ici en plus
     * pour que la liste globale (Revisions/Index.jsx) reste identique à ce que la
     * fiche dossier calcule côté client à partir de ses documents actuels.
     */
    /**
     * Documents soumis à certification : les **actes**, à l'exclusion de l'accord client.
     *
     * L'accord signé du client sur le questionnaire est un document du dossier, mais ce
     * n'est pas un acte à certifier — c'est une pièce justificative de l'étape
     * Initialisation. Le compter ici rendait la certification **invalidable à jamais** :
     * la grille n'a de point que pour les actes, donc `nombreEvalues()` ne pouvait
     * arithmétiquement pas égaler le total. Constaté sur SOC-2026-0010 : 5 points évalués
     * contre 6 documents comptés, d'où un « Accès refusé » à la validation.
     */
    public function documentsACertifier()
    {
        $this->loadMissing('dossier.documents');

        return $this->dossier->documents->where('categorie', '!=', 'accord_client');
    }

    /**
     * Actes qu'on ne peut pas certifier faute de document : aucune version, fichier disparu du
     * disque, ou document vierge produit à la place d'un modèle absent.
     *
     * Le disque est interrogé, et pas seulement la base : c'est le fichier que le certificateur lit.
     *
     * @return array<int, string> noms des actes
     */
    public function actesSansFichier(): array
    {
        $documents = $this->documentsACertifier();
        $documents->loadMissing('versionActuelle');

        return $documents->reject(fn (DocumentFichier $d) => $d->versionActuelle
            && $d->versionActuelle->source !== DocumentVersion::SOURCE_VIERGE
            && filled($d->versionActuelle->chemin_fichier)
            && Storage::disk('public')->exists($d->versionActuelle->chemin_fichier))
            ->pluck('nom')->values()->all();
    }

    private function pointsValides()
    {
        $this->loadMissing(['points', 'dossier.documents']);
        $idsDocuments = $this->documentsACertifier()->pluck('id')->map(fn ($id) => (string) $id);

        // Un point périmé (document régénéré depuis, ex. questionnaire modifié) n'est
        // plus fiable — le certificateur doit le réexaminer, donc il ne compte pas
        // comme évalué même si son etat/commentaire est conservé pour affichage.
        return $this->points->whereIn('point_id', $idsDocuments)->where('perime', false);
    }

    public function nombreConformes(): int
    {
        return $this->pointsValides()->where('etat', 'ok')->count();
    }

    public function nombreNonConformes(): int
    {
        return $this->pointsValides()->where('etat', 'a_corriger')->count();
    }

    public function nombreEvalues(): int
    {
        return $this->pointsValides()->whereNotNull('etat')->count();
    }

    public function tousEvalues(): bool
    {
        $totalActes = $this->documentsACertifier()->count();

        return $totalActes > 0 && $this->nombreEvalues() === $totalActes;
    }

    public function estValidable(): bool
    {
        return $this->tousEvalues() && $this->nombreNonConformes() === 0;
    }

    public function resetPoints(): void
    {
        // Nouveau round de certification : les points encore « à corriger » (jamais
        // régénérés depuis) et les points périmés (déjà régénérés, en attente de ce
        // nouveau round) repartent tous à zéro. Les points « ok » non périmés restent
        // — un document non retouché depuis la dernière certification n'a pas besoin
        // d'être réévalué.
        $this->points()->where(function ($q) {
            $q->where('etat', 'a_corriger')->orWhere('perime', true);
        })->delete();
        $this->update([
            'reviseur_id' => $this->dossier->reviseur_id,
            'statut'     => StatutRevision::EnAttente,
            'commentaire' => null,
            'valide_at'  => null,
            'renvoye_at' => null,
        ]);
    }

    /**
     * Suit le certificateur désigné sur le dossier, tant que la certification n'est pas validée. Ensuite
     * elle nomme celui qui a certifié, et n'en change plus.
     */
    public function suivreLeDossier(Dossier $dossier): void
    {
        if ($this->statut !== StatutRevision::Valide) {
            $this->update(['reviseur_id' => $dossier->reviseur_id]);
        }
    }

    public function valider(User $reviseur): void
    {
        $this->update([
            'reviseur_id' => $reviseur->id,
            'statut'     => StatutRevision::Valide,
            'valide_at'  => now(),
        ]);
    }

    public function renvoyer(User $reviseur, ?string $commentaire = null): void
    {
        $this->update([
            'reviseur_id' => $reviseur->id,
            'statut'      => StatutRevision::Renvoye,
            'commentaire' => $commentaire,
            'renvoye_at'  => now(),
        ]);
    }
}
