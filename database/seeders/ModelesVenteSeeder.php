<?php

namespace Database\Seeders;

use App\Enums\VarianteVente;
use App\Models\ModeleActe;
use App\Models\TypeActe;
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
     * Avec titre foncier : le site porte déjà les dix modèles, sous des noms que l'on ne connaît pas.
     * D'où le motif, qui les reconnaît au lieu de les installer en double.
     *
     * fichier => [type de document, nom, motif de reconnaissance]
     */
    private const AVEC_TITRE = [
        'imm-contrat'                => ['acte_principal', 'Contrat de vente avec titre foncier', null],
        'imm-page-garde'             => ['page_garde', 'Page de garde de vente avec titre foncier', null],
        'imm-bordereau'              => ['bordereau', 'Bordereau analytique', null],
        'imm-procuration'            => ['procuration', 'Procuration pour vendre', '/procuration/iu'],
        'imm-quittance-acompte'      => ['quittance', "Quittance d'acompte", '/quittance.*acompte/iu'],
        'imm-quittance-solde'        => ['quittance', 'Quittance de solde', '/quittance.*solde/iu'],
        'imm-preavis'                => ['preavis', 'Lettre de préavis', '/pr[ée]avis/iu'],
        'imm-notification-locataire' => ['notification_locataire', 'Notification au locataire', '/notification/iu'],
        'imm-engagement-liberation'  => ['engagement_liberation', 'Engagement de libérer les lieux', '/engagement/iu'],
        'imm-pv-achat'               => ['pv_societe', "Procès-verbal autorisant l'achat", '/proc[èe]s|\bpv\b/iu'],
    ];

    /** préfixe de fichier => [type d'acte, complément du nom, documents] */
    private const PAR_VARIANTE = [
        'san' => ['VTE-SAN', 'sans titre foncier', ['contrat', 'page-garde', 'quittance']],
        'meu' => ['VTE-MEU', 'de biens meubles', ['contrat', 'page-garde']],
    ];

    private const DOCUMENTS = [
        'contrat'    => ['acte_principal', 'Contrat de vente'],
        'page-garde' => ['page_garde', 'Page de garde de vente'],
        'quittance'  => ['quittance', 'Quittance de vente'],
    ];

    public function run(): void
    {
        self::installer();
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
                ->with('rattachements')->get();

            if ($duType->contains('chemin_fichier', $m['dest'])) {
                continue; // déjà installé
            }

            if ($m['motif'] && $present = $duType->first(fn (ModeleActe $x) => preg_match($m['motif'], $x->nom) === 1)) {
                if ($present->type_document !== $m['type']) {
                    $precises[$present->id] = $present->type_document;
                    $present->update(['type_document' => $m['type']]);
                    $present->definirRoles([$m['type']]);
                }
                continue;
            }

            $dejaServi = $duType->contains(fn (ModeleActe $x) => $x->est_actif
                && $x->type_document === $m['type']
                && ! in_array($x->chemin_fichier, self::destinations(), true));

            // Avec titre foncier, le modèle en service est celui de l'étude : pas de doublon inactif.
            if ($dejaServi && $m['code'] === 'VTE-IMM') {
                continue;
            }

            $source = base_path(self::SOURCE . "/{$m['fichier']}");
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
                'est_actif'       => ! $dejaServi,
                'applicable_tous' => false,
            ]);
            if ($modele->wasRecentlyCreated) {
                $modele->definirRoles([$m['type']]);
            }
            $modele->rattachements()->firstOrCreate(['type_acte_id' => $typeActeId, 'variante' => $m['variante']]);
        }

        return $precises;
    }

    /** @return array<int, string> */
    public static function destinations(): array
    {
        return array_column(self::modeles(), 'dest');
    }

    /** @return array<int, array{code: string, type: string, nom: string, fichier: string, dest: string, variante: ?string, motif: ?string}> */
    public static function modeles(): array
    {
        $modeles = [];

        foreach (self::AVEC_TITRE as $fichier => [$type, $nom, $motif]) {
            $modeles[] = self::ligne('VTE-IMM', $type, $nom, $fichier, null, $motif);
        }

        foreach (self::PAR_VARIANTE as $prefixe => [$code, $complement, $documents]) {
            foreach ($documents as $document) {
                [$type, $nom] = self::DOCUMENTS[$document];
                foreach (VarianteVente::cases() as $variante) {
                    $modeles[] = self::ligne(
                        $code,
                        $type,
                        "{$nom} {$complement} — " . mb_strtolower($variante->label()),
                        "{$prefixe}-{$document}-" . str_replace('_', '-', $variante->value),
                        $variante->value,
                        null,
                    );
                }
            }
        }

        return $modeles;
    }

    private static function ligne(string $code, string $type, string $nom, string $fichier, ?string $variante, ?string $motif): array
    {
        return [
            'code' => $code, 'type' => $type, 'nom' => $nom, 'variante' => $variante, 'motif' => $motif,
            'fichier' => "{$fichier}.docx", 'dest' => "modeles/vente/{$fichier}.docx",
        ];
    }
}
