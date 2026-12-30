<?php

namespace Database\Seeders;

use App\Enums\VarianteVente;
use App\Models\ModeleActe;
use App\Models\ModeleActeRattachement;
use App\Models\TypeActe;
use App\Support\SuccessionVente;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Les modèles de vente remis par l'étude le 2026-12-28 (module Vente, lot 2). Partagé par la
 * migration (base existante) et le semis (base neuve).
 *
 * Trois règles : un fichier en place n'est jamais écrasé, un modèle présent n'est ni activé ni
 * désactivé, et un nouveau modèle n'est **actif** que si aucun autre ne sert déjà ce document —
 * sinon deux contrats sortiraient dans le même dossier.
 */
class ModelesVenteSeeder extends Seeder
{
    private const SOURCE = 'Documents reçus/Modèles vente 2026-12-28';

    /**
     * Avec titre foncier, version du 2026-12-29 : les pointillés de l'étude sont devenus des champs,
     * et une société a sa présentation (celle des modèles sans titre foncier).
     */
    private const SOURCE_TITRE = 'Documents reçus/Modèles vente avec titre foncier 2026-12-29';

    /** Un dossier à part : les fichiers du 2026-12-28 portent les mêmes noms et restent en place. */
    private const DEST_TITRE = 'modeles/vente/titre-foncier';

    /**
     * Ceux des modèles avec titre foncier qui ne varient pas avec chaque couple vendeur-acheteur.
     *
     * fichier => [type de document, nom, variantes servies (`null` = toutes)]
     */
    private const TITRE_COMMUNS = [
        'imm-procuration'            => ['procuration', "Procuration pour vendre l'immeuble", null],
        'imm-preavis'                => ['preavis', 'Lettre de préavis au locataire', null],
        'imm-notification-locataire' => ['notification_locataire', 'Notification du changement de propriétaire', null],
        'imm-pv-achat'               => ['pv_societe', "Procès-verbal autorisant l'achat de l'immeuble", null],
        'imm-engagement-liberation-personne' => ['engagement_liberation', 'Engagement de libérer les lieux — vendeur personne', ['personne_personne', 'personne_societe']],
        'imm-engagement-liberation-societe'  => ['engagement_liberation', 'Engagement de libérer les lieux — vendeur société', ['societe_personne', 'societe_societe']],
    ];

    /**
     * Le site porte déjà des modèles avec titre foncier, sous des noms que l'on ne connaît pas : c'est
     * ainsi qu'on les reconnaît, pour préciser leur type puis les remplacer. Les autres types
     * (contrat, page de garde, bordereau) se reconnaissent à leur type.
     */
    private const RECONNAITRE = [
        'procuration'            => '/procuration/iu',
        'quittance'              => '/quittance/iu',
        'preavis'                => '/pr[ée]avis/iu',
        'notification_locataire' => '/notification/iu',
        'engagement_liberation'  => '/engagement/iu',
        'pv_societe'             => '/proc[èe]s|\bpv\b/iu',
    ];

    /** préfixe de fichier => [type d'acte, complément du nom, documents] */
    private const PAR_VARIANTE = [
        'imm' => ['VTE-IMM', 'avec titre foncier', ['contrat', 'page-garde', 'bordereau', 'quittance-acompte', 'quittance-solde']],
        'san' => ['VTE-SAN', 'sans titre foncier', ['contrat', 'page-garde', 'quittance']],
        'meu' => ['VTE-MEU', 'de biens meubles', ['contrat', 'page-garde']],
    ];

    private const DOCUMENTS = [
        'contrat'    => ['acte_principal', 'Contrat de vente'],
        'page-garde' => ['page_garde', 'Page de garde de vente'],
        'quittance'  => ['quittance', 'Quittance de vente'],
        'bordereau'  => ['bordereau', 'Bordereau analytique de vente'],
        'quittance-acompte' => ['quittance', "Quittance d'acompte de vente"],
        'quittance-solde'   => ['quittance', 'Quittance de solde de vente'],
    ];

    public function run(): void
    {
        self::installer();
        self::remplacerAvecTitre();
        self::preparerHeritiers();
    }

    /** Où l'étude déposera les modèles d'une vente par des héritiers. */
    private const DEST_HERITIERS = 'modeles/vente/heritiers';

    /**
     * La vente par des héritiers (2026-12-30) : l'emplacement de chaque modèle, **sans fichier**. L'acte
     * entre au dossier avec « Modèle à téléverser », et l'étude peut y déposer le sien.
     *
     * Actifs malgré l'absence de fichier : inactifs, rien n'annoncerait l'acte au dossier, et il se
     * certifierait sans contrat.
     *
     * @return array<int, int> les modèles créés
     */
    public static function preparerHeritiers(): array
    {
        $types  = TypeActe::whereIn('code', SuccessionVente::TYPES_ACTES)->pluck('id', 'code');
        $crees  = [];

        foreach (self::heritiers() as $m) {
            $rattachements = array_filter($m['rattachements'], fn (array $r) => isset($types[$r[0]]));
            if ($rattachements === []) {
                continue;
            }
            $modele = ModeleActe::firstOrCreate(['nom' => $m['nom']], [
                'type_document' => $m['type'], 'chemin_fichier' => $m['dest'], 'version' => '1.0', 'est_actif' => true, 'applicable_tous' => false,
            ]);
            // Un modèle déjà là appartient à l'étude : on n'y touche plus.
            if (! $modele->wasRecentlyCreated) {
                continue;
            }
            $modele->definirRoles([$m['type']]);
            foreach ($rattachements as [$code, $variante]) {
                $modele->rattachements()->firstOrCreate(['type_acte_id' => $types[$code], 'variante' => $variante]);
            }
            $crees[] = $modele->id;
        }

        return $crees;
    }

    /** @return array<int, array{type: string, nom: string, dest: string, rattachements: array<int, array{0: string, 1: string}>}> */
    public static function heritiers(): array
    {
        $variantes = array_filter(VarianteVente::cases(), fn (VarianteVente $v) => $v->vendeurHeritiers());
        $modeles   = [];

        // Le conseil de famille ne dépend ni du titre du bien, ni de l'acheteur : un modèle pour tous.
        $partout = [];
        foreach (SuccessionVente::TYPES_ACTES as $code) {
            foreach ($variantes as $variante) {
                $partout[] = [$code, $variante->value];
            }
        }
        foreach (['pv_conseil_famille' => 'Procès-verbal de conseil de famille', 'feuille_presence' => 'Feuille de présence du conseil de famille'] as $type => $nom) {
            $modeles[] = ['type' => $type, 'nom' => $nom, 'dest' => self::DEST_HERITIERS . '/' . str_replace('_', '-', $type) . '.docx', 'rattachements' => $partout];
        }

        foreach (['imm' => 'VTE-IMM', 'san' => 'VTE-SAN'] as $prefixe => $code) {
            foreach (['contrat', 'page-garde', 'quittance'] as $document) {
                [$type, $nom] = self::DOCUMENTS[$document];
                foreach ($variantes as $variante) {
                    $modeles[] = [
                        'type' => $type,
                        'nom'  => "{$nom} " . self::PAR_VARIANTE[$prefixe][1] . ' — ' . mb_strtolower($variante->label()),
                        'dest' => self::DEST_HERITIERS . "/{$prefixe}-{$document}-" . str_replace('_', '-', $variante->value) . '.docx',
                        'rattachements' => [[$code, $variante->value]],
                    ];
                }
            }
        }

        return $modeles;
    }

    /** Un modèle de la vente par des héritiers ne remplace ni n'empêche ceux des autres ventes. */
    private static function serventDesHeritiers(ModeleActe $modele): bool
    {
        return $modele->rattachements->isNotEmpty()
            && $modele->rattachements->every(fn (ModeleActeRattachement $r) => (bool) VarianteVente::tryFrom((string) $r->variante)?->vendeurHeritiers());
    }

    /**
     * Met en service les modèles avec titre foncier du 2026-12-29, à la place de ceux qui servaient.
     *
     * Demandé par l'étude : les anciens laissaient en pointillés fixes des données pourtant saisies,
     * ne prévoyaient que des personnes, et sept d'entre eux étaient inactifs. Ils sont **éteints**,
     * jamais supprimés ni écrasés ; un modèle partagé avec un autre type d'acte ne perd que son
     * rattachement à cette vente.
     *
     * @return array{eteints: array<int, int>, detaches: array<int, array{modele_acte_id: int, type_acte_id: int, variante: ?string}>, installes: array<int, int>}
     */
    public static function remplacerAvecTitre(): array
    {
        $fait = ['eteints' => [], 'detaches' => [], 'installes' => []];
        if (! $imm = TypeActe::where('code', 'VTE-IMM')->value('id')) {
            return $fait;
        }

        $nouveaux = array_values(array_filter(self::modeles(), fn (array $m) => $m['code'] === 'VTE-IMM'));
        $types = array_unique(array_column($nouveaux, 'type'));
        $anciens = ModeleActe::whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $imm))->with('rattachements')
            ->whereIn('type_document', $types)->whereNotIn('chemin_fichier', array_column($nouveaux, 'dest'))->get()
            ->reject(fn (ModeleActe $m) => self::serventDesHeritiers($m));

        foreach ($nouveaux as $m) {
            $modele = ModeleActe::where('chemin_fichier', $m['dest'])->first();
            if (! $modele) {
                $modele = self::creer($m, $imm, true);
                $fait['installes'][] = $modele->id;
            } elseif (! $modele->est_actif) {
                $modele->update(['est_actif' => true]);
                $fait['installes'][] = $modele->id;
            }
        }

        foreach ($anciens as $ancien) {
            if ($ancien->rattachements->contains(fn (ModeleActeRattachement $r) => $r->type_acte_id !== $imm)) {
                foreach ($ancien->rattachements->where('type_acte_id', $imm) as $r) {
                    $fait['detaches'][] = $r->only(['modele_acte_id', 'type_acte_id', 'variante']);
                    $r->delete();
                }
            } elseif ($ancien->est_actif) {
                $ancien->update(['est_actif' => false]);
                $fait['eteints'][] = $ancien->id;
            }
        }

        return $fait;
    }

    private static function creer(array $m, int $typeActeId, bool $actif): ModeleActe
    {
        $source = base_path("{$m['source']}/{$m['fichier']}");
        if (! is_file($source)) {
            throw new \RuntimeException("Modèle de vente introuvable : {$source}");
        }
        if (! Storage::disk('local')->exists($m['dest'])) {
            Storage::disk('local')->put($m['dest'], file_get_contents($source));
        }

        $modele = ModeleActe::firstOrCreate(['nom' => $m['nom']], [
            'type_document'   => $m['type'],
            'chemin_fichier'  => $m['dest'],
            'version'         => '1.0',
            'est_actif'       => $actif,
            'applicable_tous' => false,
        ]);
        if ($modele->wasRecentlyCreated) {
            $modele->definirRoles([$m['type']]);
        }
        foreach ($m['variantes'] as $variante) {
            $modele->rattachements()->firstOrCreate(['type_acte_id' => $typeActeId, 'variante' => $variante]);
        }

        return $modele;
    }

    /** @return array<int, string> modèles dont le type a été précisé : id => ancien type */
    public static function installer(): array
    {
        $types  = TypeActe::pluck('id', 'code');
        $precises = [];

        foreach (self::modeles() as $m) {
            if (! $typeActeId = $types[$m['code']] ?? null) {
                continue;
            }

            $duType = ModeleActe::whereHas('rattachements', fn ($q) => $q->where('type_acte_id', $typeActeId))
                ->with('rattachements')->get()->reject(fn (ModeleActe $x) => self::serventDesHeritiers($x));

            if ($duType->contains('chemin_fichier', $m['dest'])) {
                continue; // déjà installé
            }

            $reconnus = $m['motif'] === null ? collect() : $duType->filter(
                fn (ModeleActe $x) => ! in_array($x->chemin_fichier, self::destinations(), true) && preg_match($m['motif'], $x->nom) === 1,
            );
            foreach ($reconnus as $present) {
                if ($present->type_document !== $m['type']) {
                    $precises[$present->id] = $present->type_document;
                    $present->update(['type_document' => $m['type']]);
                    $present->definirRoles([$m['type']]);
                }
            }
            if ($reconnus->isNotEmpty()) {
                continue;
            }

            $dejaServi = $duType->contains(fn (ModeleActe $x) => $x->est_actif
                && $x->type_document === $m['type']
                && ! in_array($x->chemin_fichier, self::destinations(), true));

            // Avec titre foncier, le modèle en service est celui de l'étude : pas de doublon inactif.
            if ($dejaServi && $m['code'] === 'VTE-IMM') {
                continue;
            }

            self::creer($m, $typeActeId, ! $dejaServi);
        }

        return $precises;
    }

    /** @return array<int, string> */
    public static function destinations(): array
    {
        return array_column(self::modeles(), 'dest');
    }

    /** @return array<int, array{code: string, type: string, nom: string, source: string, fichier: string, dest: string, variantes: array<int, ?string>, motif: ?string}> */
    public static function modeles(): array
    {
        $modeles = [];

        foreach (self::TITRE_COMMUNS as $fichier => [$type, $nom, $variantes]) {
            $modeles[] = self::ligne('VTE-IMM', $type, $nom, $fichier, $variantes ?? [null]);
        }

        foreach (self::PAR_VARIANTE as $prefixe => [$code, $complement, $documents]) {
            foreach ($documents as $document) {
                [$type, $nom] = self::DOCUMENTS[$document];
                foreach (VarianteVente::ordinaires() as $variante) {
                    $modeles[] = self::ligne(
                        $code,
                        $type,
                        "{$nom} {$complement} — " . mb_strtolower($variante->label()),
                        "{$prefixe}-{$document}-" . str_replace('_', '-', $variante->value),
                        [$variante->value],
                    );
                }
            }
        }

        return $modeles;
    }

    private static function ligne(string $code, string $type, string $nom, string $fichier, array $variantes): array
    {
        $titre = $code === 'VTE-IMM';

        return [
            'code' => $code, 'type' => $type, 'nom' => $nom, 'variantes' => $variantes,
            'motif' => $titre ? (self::RECONNAITRE[$type] ?? null) : null,
            'source' => $titre ? self::SOURCE_TITRE : self::SOURCE,
            'fichier' => "{$fichier}.docx", 'dest' => ($titre ? self::DEST_TITRE : 'modeles/vente') . "/{$fichier}.docx",
        ];
    }
}
