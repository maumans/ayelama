<?php

namespace App\Support;

use App\Models\DocumentFichier;
use App\Models\Dossier;
use App\Models\Formalite;
use App\Models\Partie;
use App\Models\Societe;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Log;

/**
 * Les documents dont le propriétaire a disparu, ou n'est pas celui qui les a reçus (décision #188).
 *
 * `document_fichiers` désigne son propriétaire par `documentable_type` / `documentable_id`, sans clé
 * étrangère : un propriétaire retiré de la base hors de l'application laisse ses documents derrière
 * lui, et le prochain propriétaire qui reçoit le même numéro les **hérite**. Constaté en production
 * le 2026-12-21 : 99 documents, dont deux actes de modification de SARLU affichés sur une SA.
 *
 * Un document est orphelin quand son propriétaire **n'existe plus** (corbeille comprise : un
 * dossier à la corbeille garde ses documents) ou qu'il est **plus récent que le document** — un
 * document ne peut pas précéder celui à qui il appartient.
 */
class DocumentsOrphelins
{
    /** Les seuls propriétaires de documents (`morphMany(DocumentFichier::class, 'documentable')`). */
    public const PROPRIETAIRES = [Dossier::class, Partie::class, Formalite::class, Societe::class];

    /**
     * @return list<array{document: DocumentFichier, raison: string}>
     */
    public static function reperer(): array
    {
        $trouves = [];

        $documents = DocumentFichier::whereNull('detache_le')->where('documentable_id', '!=', 0)->orderBy('id')->get();
        foreach ($documents->groupBy('documentable_type') as $type => $lot) {
            if (! in_array($type, self::PROPRIETAIRES, true)) {
                foreach ($lot as $doc) {
                    $trouves[] = ['document' => $doc, 'raison' => "propriétaire d'un type inconnu ({$type})"];
                }
                continue;
            }

            $requete = in_array(SoftDeletes::class, class_uses_recursive($type), true) ? $type::withTrashed() : $type::query();
            $proprietaires = $requete->whereIn('id', $lot->pluck('documentable_id')->unique())->get()->keyBy('id');

            foreach ($lot as $doc) {
                $p = $proprietaires->get($doc->documentable_id);
                if (! $p) {
                    $trouves[] = ['document' => $doc, 'raison' => 'propriétaire disparu'];
                } elseif ($p->created_at && $doc->created_at && $doc->created_at->lt($p->created_at)) {
                    $trouves[] = ['document' => $doc, 'raison' => "plus ancien que son propriétaire (créé le {$p->created_at})"];
                }
            }
        }

        return $trouves;
    }

    /**
     * Détache sans rien supprimer : la ligne, ses versions et son fichier restent, avec leur origine.
     */
    public static function detacher(DocumentFichier $doc, string $raison): void
    {
        $origine = $doc->documentable_type . '#' . $doc->documentable_id;

        Log::warning("Document orphelin détaché : « {$doc->nom} » (#{$doc->id}) de {$origine} — {$raison}");

        $doc->forceFill([
            'detache_de'      => $origine,
            'detache_le'      => now(),
            'documentable_id' => 0,
        ])->save();
    }

    /**
     * Un propriétaire **qui vient d'être créé** n'a encore aucun document : ceux qui portent déjà
     * son type et son numéro sont ceux d'un prédécesseur retiré de la base. Ils sont détachés avant
     * qu'il ne les affiche.
     */
    public static function protegerNouveauProprietaire(Model $proprietaire): void
    {
        $heritage = DocumentFichier::where('documentable_type', $proprietaire::class)
            ->where('documentable_id', $proprietaire->getKey())
            ->get();

        foreach ($heritage as $doc) {
            self::detacher($doc, 'hérité par un nouveau ' . class_basename($proprietaire) . ' au même numéro');
        }
    }
}
