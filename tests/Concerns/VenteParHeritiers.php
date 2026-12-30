<?php

namespace Tests\Concerns;

use App\Enums\RoleUtilisateur;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Support\SuccessionVente;

/** Des ventes par des héritiers inventés : les réponses et les parties, telles que le formulaire les envoie. */
trait VenteParHeritiers
{
    protected User $admin;

    protected function preparerEtude(): void
    {
        config(['actes.conversion_pdf.pages_a_la_generation' => false, 'actes.conversion_pdf.binaire' => '']);
        $this->isolerLeStockage();
        $this->admin = User::factory()->create(['actif' => true]);
        $this->admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire, RoleUtilisateur::Reviseur]);
        $this->seed(\Database\Seeders\TypeActeSeeder::class);
        ModeleActe::query()->delete();
        $this->actingAs($this->admin);
    }

    /**
     * Un petit modèle Word d'essai. Un paragraphe est un texte, ou une liste de morceaux [texte, gras ?].
     * Aucun texte de l'étude : seulement de quoi lire les balises.
     */
    protected function poserModele(string $chemin, array $paragraphes): void
    {
        $word    = new \PhpOffice\PhpWord\PhpWord;
        $section = $word->addSection();
        foreach ($paragraphes as $paragraphe) {
            $ligne = $section->addTextRun();
            foreach (is_array($paragraphe) ? $paragraphe : [[$paragraphe, false]] as [$texte, $gras]) {
                $ligne->addText($texte, ['bold' => $gras]);
            }
        }
        \Illuminate\Support\Facades\Storage::disk('local')->makeDirectory(dirname($chemin));
        \PhpOffice\PhpWord\IOFactory::createWriter($word, 'Word2007')->save(\Illuminate\Support\Facades\Storage::disk('local')->path($chemin));
    }

    /** Le modèle d'essai prend la place prévue pour celui de l'étude. */
    protected function modeleHeritiers(string $type, array $paragraphes, string $code = 'VTE-IMM', string $variante = 'heritiers_personne'): ModeleActe
    {
        $modele = ModeleActe::where('type_document', $type)->with('rattachements.typeActe')->get()
            ->sole(fn (ModeleActe $m) => $m->rattachements->contains(fn ($r) => $r->variante === $variante && $r->typeActe->code === $code));
        $this->poserModele($modele->chemin_fichier, $paragraphes);

        return $modele;
    }

    protected function xmlDe(\App\Models\DocumentFichier $document): string
    {
        $zip = new \ZipArchive;
        self::assertTrue($zip->open(\Illuminate\Support\Facades\Storage::disk('public')->path($document->fresh()->versionActuelle->chemin_fichier)));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }

    /** @return array<int, string> les paragraphes de l'acte */
    protected function lignesDe(Dossier $dossier, string $type): array
    {
        $xml   = $this->xmlDe($dossier->documents()->where('categorie', $type)->sole());
        $texte = html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');

        return array_values(array_filter(array_map(trim(...), explode("\n", str_replace(["\u{A0}", "\u{202F}"], ' ', $texte)))));
    }

    protected static function heritier(string $nom, array $plus = []): array
    {
        return $plus + ['prenom_nom' => $nom, 'civilite' => 'M.', 'lien' => 'Fils', 'pere_nom' => 'Zz PERE', 'mere_nom' => 'Zz MERE', 'ne_a' => 'Zzville',
            'date_naissance' => '15/03/1985', 'nationalite' => 'Guinéenne', 'profession' => 'Commerçant', 'situation_matrimoniale' => 'Célibataire',
            'demeurant_ville' => 'Zzville', 'commune' => 'Zzcommune', 'quartier' => 'Zzquartier', 'pays' => 'Guinée', 'piece_type' => 'Passeport',
            'piece_numero' => 'ZZ0001', 'piece_delivree_le' => '01/02/2022', 'piece_delivree_a' => 'Zzville', 'piece_expire_le' => '01/02/2032',
            'est_represente' => false];
    }

    /** Représenté par un autre héritier de la liste. */
    protected static function parHeritier(string $nom, array $plus = []): array
    {
        return $plus + ['est_represente' => true, 'repr_qui' => SuccessionVente::REPRESENTANT_HERITIER, 'repr_heritier' => $nom,
            'representation_motif' => 'Procuration', 'repr_titre_date' => '01/02/2027'];
    }

    /** Représenté par quelqu'un d'extérieur. */
    protected static function parTiers(string $nom, string $motif = 'Procuration', array $plus = []): array
    {
        return $plus + ['est_represente' => true, 'repr_qui' => 'Un tiers', 'repr_prenom_nom' => $nom, 'repr_civilite' => 'Mme',
            'representation_motif' => $motif, 'repr_titre_date' => '01/02/2027'];
    }

    protected static function succession(array $heritiers, array $branches = [], array $plus = []): array
    {
        return $plus + [
            'pp.type_personne' => SuccessionVente::NATURE,
            'succ.defunt_civilite' => 'M.', 'succ.defunt_nom' => 'Zz DEFUNT', 'succ.defunt_profession' => 'Commerçant', 'succ.defunt_domicile' => 'Zzquartier, Zzville',
            'succ.deces_date' => '02/01/2020', 'succ.deces_lieu' => 'Zzville',
            'succ.jugement_numero' => 'J-1', 'succ.jugement_tribunal' => 'Tribunal de Zzville', 'succ.jugement_date' => '05/06/2021',
            'succ.branches' => $branches, 'succ.heritiers' => $heritiers,
            'pvf.origine' => SuccessionVente::PV_ETUDE, 'pvf.date' => '20/02/2027',
            'acq.type_personne' => 'Personne physique', 'acq.civilite' => 'M.', 'acq.prenom_nom' => 'Zz ACQUEREUR', 'acq.ne_a' => 'Zzville',
            'acq.date_naissance' => '15/03/1985', 'acq.piece_type' => 'Passeport', 'acq.piece_numero' => 'ZZ0002',
            'acq.piece_delivree_le' => '01/02/2022', 'acq.piece_delivree_a' => 'Zzville', 'acq.piece_expire_le' => '01/02/2032',
            'bien.parcelle_numero' => '12', 'bien.lot' => '7', 'bien.lieu_de' => 'Zzlieu', 'bien.superficie' => '500', 'bien.usage' => 'Habitation',
            'bien.prix_vente_chiffres' => '900000000', 'vente.date_acte' => '10/03/2027', 'fiscalite.regime' => \App\Support\DocumentsVente::TARIF_NORMAL,
        ];
    }

    protected static function branche(string $nom, array $plus = []): array
    {
        return $plus + ['civilite' => 'M.', 'nom' => $nom, 'jugement_numero' => "J-{$nom}", 'jugement_tribunal' => 'Tribunal de Zzville', 'jugement_date' => '07/08/2022'];
    }

    /** Même travail que `buildPartiesPayload()` (partiesPayload.js), pour ces ventes. */
    protected static function partiesDe(array $donnees): array
    {
        $parties = [['nom' => $donnees['acq.prenom_nom'], 'role' => 'acheteur', 'type_personne' => 'physique', 'donnees_prefixe' => 'acq', 'cle_locale' => 'acq']];
        $rangs   = array_flip(array_map(SuccessionVente::cleNom(...), array_column($donnees['succ.heritiers'], 'prenom_nom')));

        foreach ($donnees['succ.heritiers'] as $i => $h) {
            $partie = ['nom' => $h['prenom_nom'], 'role' => 'heritier', 'type_personne' => 'physique', 'donnees_bloc' => 'succ.heritiers', 'donnees_index' => $i, 'cle_locale' => "h{$i}"];
            if ($h['est_represente'] ?? false) {
                $autre  = ($h['repr_qui'] ?? null) === SuccessionVente::REPRESENTANT_HERITIER ? $rangs[SuccessionVente::cleNom($h['repr_heritier'] ?? null)] ?? null : false;
                $partie += $autre === null ? [] : ['represente_par_cle' => $autre === false ? "r{$i}" : "h{$autre}",
                    'representation_motif' => $h['representation_motif'] === 'Procuration' ? 'procuration' : 'legale', 'representation_titre_date' => '2027-02-01'];
                if ($autre === false) {
                    $parties[] = ['nom' => $h['repr_prenom_nom'], 'role' => 'mandataire', 'type_personne' => 'physique', 'cle_locale' => "r{$i}"];
                }
            }
            $parties[] = $partie;
        }

        return $parties;
    }

    protected function creerVente(array $donnees, string $code = 'VTE-IMM'): Dossier
    {
        $client = \App\Models\Client::create(['type' => 'physique', 'nom_famille' => 'ZZDEMANDEUR', 'prenoms' => 'Fictif']);
        $this->post('/dossiers', ['type_acte_id' => TypeActe::where('code', $code)->value('id'), 'objet' => 'Vente fictive', 'notaire_id' => $this->admin->id,
            'reviseur_id' => $this->admin->id, 'client_principal_id' => $client->id, 'donnees' => $donnees, 'parties' => self::partiesDe($donnees)])->assertSessionHasNoErrors();

        return Dossier::latest('id')->firstOrFail();
    }

    /** La vente créée, puis ses actes demandés : l'étude les produit d'un clic, jamais à la création. */
    protected function vendreEtProduire(array $donnees, string $code = 'VTE-IMM'): Dossier
    {
        $dossier = $this->creerVente($donnees, $code);
        app(\App\Services\ActesGeneratorService::class)->produireActes($dossier);

        return $dossier->fresh();
    }

    protected function enregistrer(Dossier $dossier, array $donnees): Dossier
    {
        $enBase  = $dossier->parties()->get();
        $parties = array_map(fn (array $p) => $p + array_filter(['partie_id' => $enBase->where('role', $p['role'])->firstWhere('nom', $p['nom'])?->id]), self::partiesDe($donnees));
        $this->patch("/dossiers/{$dossier->reference}/questionnaire", ['donnees' => $donnees, 'parties' => $parties,
            'managedRoles' => ['vendeur', 'co_vendeur', 'heritier', 'acheteur', 'co_acheteur']])->assertSessionHasNoErrors()->assertRedirect();

        return $dossier->fresh();
    }
}
