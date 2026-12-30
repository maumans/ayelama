<?php

namespace App\Services;

use App\Models\DocumentFichier;
use App\Models\DocumentVersion;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Support\CheminModele;
use App\Support\ControlesSuccession;
use App\Support\DocumentsVente;
use App\Support\VariantesTypeActe;
use App\Support\VocabulaireSociete;
use Illuminate\Support\Facades\Storage;

/**
 * Les actes qu'un dossier de société exige et qui n'y sont pas, **avec la raison** (2026-12-30).
 *
 * L'encart « actes manquants » ne montrait que ce que l'application savait produire. Un acte sans modèle
 * — le procès-verbal d'une modification, le premier conseil d'une SAU — n'apparaissait donc nulle part,
 * et le dossier se certifiait sans lui (SOC-2026-0018, 0021 à 0023).
 *
 * Sont concernés les types d'actes **déclinés**, seuls à avoir une liste attendue : ailleurs, les actes
 * sont par définition ceux des modèles actifs. Les ventes ont leur propre écran.
 */
class ActesRequisService
{
    /** Où l'absence arrête la certification. La dissolution est signalée sans bloquer : rien ne l'a demandé. */
    private const BLOQUANTS = ['SOC-MOD', 'SOC-SAU', 'SOC-SUC'];

    public function __construct(private ActesGeneratorService $generateur) {}

    /**
     * @return array<int, array{nom: string, libelle: string, type_document: string, raison: string, productible: bool, document_id: ?int}>
     */
    public function absents(Dossier $dossier): array
    {
        $code = $dossier->typeActe?->code;
        if (! VariantesTypeActe::existePour($code) || DocumentsVente::concerne($code)) {
            return [];
        }

        $dossier->loadMissing('documents.versionActuelle', 'questionnaire', 'typeActe', 'societe');
        $prevus  = $this->generateur->actesPrevusPour($dossier);
        $noms    = array_column($prevus, 'nom');
        $forme   = $this->forme($dossier);
        $absents = [];

        foreach ($prevus as $prevu) {
            $candidats = $dossier->documents->filter(fn (DocumentFichier $d) => $d->nom === $prevu['nom']
                // Déposé à la main sous un autre nom, son type le désigne — sauf s'il porte celui d'un
                // autre acte prévu : deux bulletins ne se remplacent pas.
                || ($d->categorie === $prevu['type_document'] && ! in_array($d->nom, $noms, true)));

            if ($candidats->contains(fn (DocumentFichier $d) => self::aUnFichier($d))) {
                continue;
            }

            // Un acte resté sans fichier se produit dès que son modèle est chargé.
            $productible = ($candidats->isEmpty() || ($candidats->every(fn (DocumentFichier $d) => $d->attendSonModele())
                    && CheminModele::existe($prevu['modele']?->chemin_fichier)))
                && $this->generateur->peutProduire($dossier, $prevu);

            $absents[] = [
                'nom'           => $prevu['nom'],
                'libelle'       => VocabulaireSociete::selonForme($prevu['nom'], $forme),
                'type_document' => $prevu['type_document'],
                'raison'        => match (true) {
                    $productible             => "Pas encore produit : utilisez « Produire les actes manquants ».",
                    $candidats->isNotEmpty() => "Modèle à téléverser. D'ici là, déposez l'acte établi à la main.",
                    default                  => $this->raison($dossier, $prevu['type_document'], $prevu['nom']),
                },
                'productible'   => $productible,
                'document_id'   => $candidats->first()?->id,
            ];
        }

        return $absents;
    }

    /**
     * Ce qui interdit de certifier, en phrases. Partagé par l'avancement, le panneau et la certification.
     *
     * @return array<int, array{cle: string, texte: string}>
     */
    public function blocages(Dossier $dossier): array
    {
        $blocages = [];

        if (in_array($dossier->typeActe?->code, self::BLOQUANTS, true)) {
            foreach ($this->absents($dossier) as $absent) {
                $blocages[] = ['cle' => 'actes_requis', 'texte' => "Acte requis absent — « {$absent['libelle']} ». {$absent['raison']}"];
            }
        }

        foreach ($dossier->documents as $document) {
            if ($document->articlesEnAttente() !== []) {
                $blocages[] = ['cle' => 'statuts_a_reprendre', 'texte' => sprintf(
                    '« %s » à compléter à la main : %s. Déposez la version corrigée, puis confirmez.',
                    $document->nom,
                    implode(' ; ', array_unique(array_column($document->articlesEnAttente(), 'article'))),
                )];
            }
        }

        return [...$blocages, ...ControlesSuccession::blocages($dossier)];
    }

    /**
     * Les lignes de la proforma qui facturent l'enregistrement d'un acte absent : une modification
     * citait un procès-verbal et une DNSV que l'application ne produit pas, sans que la note le dise.
     * Signalées, jamais retirées : le droit reste dû si l'étude dépose l'acte elle-même.
     *
     * @return array<int, string>
     */
    public function lignesSansActe(Dossier $dossier): array
    {
        $note = $dossier->factures()->principales()->latest('id')->with('lignes')->first();
        if (! $note?->estProforma()) {
            return [];
        }

        $absents = array_column($this->absents($dossier), 'type_document');
        $manque  = fn (string $debut) => array_filter($absents, fn (string $t) => str_starts_with($t, $debut)) !== [];

        return $note->lignes->pluck('designation')
            ->filter(fn (?string $d) => (preg_match('/proc[èe]s[- ]verbal|\bPV\b/iu', (string) $d) && $manque('pv'))
                || (preg_match('/DNSV|d[ée]claration (notari[ée]e )?de souscription/iu', (string) $d) && $manque('dnsv')))
            ->unique()->values()->all();
    }

    /** Types de document que l'étude peut déposer elle-même sur ce dossier. @return array<int, string> */
    public function typesDeposables(Dossier $dossier): array
    {
        return array_values(array_unique(array_column($this->absents($dossier), 'type_document')));
    }

    private function raison(Dossier $dossier, string $type, string $nom): string
    {
        if ($type === 'statuts_maj') {
            return "Les statuts en vigueur de la société sont introuvables ou ne sont pas au format Word : déposez les statuts mis à jour.";
        }

        $modele = ModeleActe::pourTypeActe($dossier->type_acte_id)->where('type_document', $type)->get()
            ->sortByDesc(fn (ModeleActe $m) => $m->nom === $nom)->first();

        if (! $modele) {
            return "Aucun modèle n'a été fourni par l'étude : déposez l'acte établi à la main.";
        }

        $chemin = (string) $modele->chemin_fichier;
        $existe = CheminModele::existe($chemin);

        return $existe
            ? "Le modèle existe mais n'est pas activé : il doit être relu par l'étude. D'ici là, déposez l'acte établi à la main."
            : "Aucun modèle n'a été fourni par l'étude : déposez l'acte établi à la main.";
    }

    public function forme(Dossier $dossier): ?string
    {
        return $dossier->questionnaire?->donnees['soc.forme']
            ?? \App\Enums\FormeSociete::depuisCodeTypeActe($dossier->typeActe?->code)?->value
            ?? $dossier->societe?->forme;
    }

    private static function aUnFichier(DocumentFichier $document): bool
    {
        $version = $document->versionActuelle;

        return $version
            && $version->source !== DocumentVersion::SOURCE_VIERGE
            && filled($version->chemin_fichier)
            && Storage::disk('public')->exists($version->chemin_fichier);
    }
}
