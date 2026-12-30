<?php

namespace Tests\Feature;

use App\Enums\EtapeDossier;
use App\Enums\RoleUtilisateur;
use App\Models\Dossier;
use App\Models\ModeleActe;
use App\Models\TypeActe;
use App\Models\User;
use App\Services\ActesGeneratorService;
use App\Support\DocumentsVente;
use Database\Seeders\ModelesVenteSeeder;
use Database\Seeders\TypeActeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\StockageIsole;
use Tests\TestCase;

/**
 * Les ventes ordinaires, à un puis deux vendeurs, mot pour mot.
 *
 * La référence (`tests/Fixtures/ventes-ordinaires.json`) a été relevée **avant** la vente par des
 * héritiers (2026-12-30) : ce chantier ne devait pas toucher une ligne de ces actes. Quand l'étude
 * change un modèle, la relever de nouveau : `VENTES_REFERENCE=1 php artisan test --filter=VenteOrdinaireInchangee`,
 * puis relire la différence avant de la commiter. Personnes et biens inventés.
 */
class VenteOrdinaireInchangeeTest extends TestCase
{
    use RefreshDatabase, StockageIsole;

    private const REFERENCE = 'tests/Fixtures/ventes-ordinaires.json';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-10 10:00');
        config(['actes.conversion_pdf.pages_a_la_generation' => false, 'actes.conversion_pdf.binaire' => '']);
        $this->isolerLeStockage();
        $this->seed(TypeActeSeeder::class);
        ModeleActe::query()->delete();
        ModelesVenteSeeder::installer();
    }

    private static function personne(string $civilite, string $nom, string $piece): array
    {
        return ['type_personne' => 'Personne physique', 'civilite' => $civilite, 'prenom_nom' => $nom, 'pere_nom' => 'Zz PERE', 'mere_nom' => 'Zz MERE',
            'ne_a' => 'Zzville', 'date_naissance' => '15/03/1985', 'nationalite' => 'Guinéenne', 'profession' => 'Commerçant', 'situation_matrimoniale' => 'Célibataire',
            'demeurant_ville' => 'Zzville', 'commune' => 'Zzcommune', 'quartier' => 'Zzquartier', 'pays' => 'Guinée', 'piece_type' => $piece, 'piece_numero' => 'ZZ0001',
            'piece_delivree_le' => '01/02/2022', 'piece_delivree_a' => 'Zzville', 'piece_autorite' => 'l’autorité fictive', 'piece_expire_le' => '01/02/2032',
            'telephone' => '600000042', 'est_represente' => false];
    }

    private static function donnees(int $vendeurs, bool $complet): array
    {
        $cles = fn (string $p, array $v) => collect($v)->mapWithKeys(fn ($x, $k) => ["{$p}.{$k}" => $x])->all();
        $donnees = $cles('pp', self::personne('M.', 'Zz VENDEUR', 'Passeport')) + $cles('acq', self::personne('Mme', 'Zz ACHETEUSE', "Carte d'identité"));
        if ($vendeurs > 1) {
            $donnees['co_vendeurs'] = [self::personne('Mme', 'Zz SECONDE', 'Passeport')];
        }
        if (! $complet) {
            unset($donnees['pp.piece_delivree_le'], $donnees['pp.piece_expire_le'], $donnees['pp.date_naissance']);
        }

        return $donnees + [
            'fiscalite.regime' => DocumentsVente::TARIF_NORMAL, 'vente.date_acte' => '10/03/2027',
            'bien.parcelle_numero' => '12', 'bien.lot' => '7', 'bien.lieu_de' => 'Zzlieu', 'bien.prefecture' => 'Zzprefecture', 'bien.ville' => 'Zzville',
            'bien.quartier' => 'Zzq', 'bien.commune' => 'Zzc', 'bien.nature_terrain' => 'un terrain fictif', 'bien.usage' => 'Habitation', 'bien.superficie' => '500',
            'bien.origine_mode' => 'Achat', 'bien.ancien_proprietaire_civilite' => 'Madame', 'bien.ancien_proprietaire_nom' => 'Zz ANCIENNE',
            'bien.autorisation_occuper' => 'attestation fictive', 'bien.autorisation_date' => '05/05/2015', 'bien.plan_auteur' => 'cadastre', 'bien.plan_date' => '10/01/2020',
            'bien.prix_vente_chiffres' => '900000000', 'bien.occupe' => false, 'bien.nature_batiment' => 'un bâtiment fictif', 'bien.batiment' => 'un bâtiment fictif',
            'bien.pcp' => 'PCP-0', 'bien.titre_foncier_numero' => '0001', 'bien.titre_foncier_date' => '03/04/2010', 'bien.titre_foncier_volume' => '5',
            'bien.titre_foncier_folio' => '9', 'bien.livre_foncier_ville' => 'Zzville', 'bien.origine_acte_nature' => 'acte fictif', 'bien.origine_acte_date' => '01/01/2011',
            'bien.origine_depot_notaire' => 'déposé chez Maître Zz', 'bien.origine_bordereau' => '77',
            'echeancier' => [['nature' => 'Solde', 'montant_chiffres' => '900000000', 'date_limite' => '02/06/2027']],
        ];
    }

    public static function ventes(): array
    {
        $cas = [];
        foreach (['VTE-IMM', 'VTE-SAN'] as $code) {
            $cas["{$code}, un vendeur"] = [$code, 1, true];
            $cas["{$code}, deux vendeurs"] = [$code, 2, true];
            $cas["{$code}, dates absentes"] = [$code, 1, false];
        }

        return $cas;
    }

    #[DataProvider('ventes')]
    public function test_les_actes_d_une_vente_ordinaire_ne_changent_pas(string $code, int $vendeurs, bool $complet): void
    {
        $admin = User::factory()->create(['actif' => true, 'name' => 'Zz NOTAIRE']);
        $admin->syncRoles([RoleUtilisateur::Administrateur, RoleUtilisateur::Notaire, RoleUtilisateur::Reviseur]);
        $admin->forceFill(['initiales' => 'ZZ'])->save();
        $this->actingAs($admin);

        $dossier = Dossier::create(['reference' => 'TST-ORD-000001', 'type_acte_id' => TypeActe::where('code', $code)->value('id'), 'etape' => EtapeDossier::Edition,
            'redacteur_id' => $admin->id, 'notaire_id' => $admin->id, 'reviseur_id' => $admin->id, 'objet' => 'Vente fictive de test']);
        $dossier->questionnaire()->create(['donnees' => self::donnees($vendeurs, $complet)]);
        foreach (['pp' => ['vendeur', 'Zz VENDEUR'], 'acq' => ['acheteur', 'Zz ACHETEUSE']] as $prefixe => [$role, $nom]) {
            $dossier->parties()->create(['nom' => $nom, 'role' => $role, 'type_personne' => 'physique', 'donnees_prefixe' => $prefixe]);
        }
        if ($vendeurs > 1) {
            $dossier->parties()->create(['nom' => 'Zz SECONDE', 'role' => 'co_vendeur', 'type_personne' => 'physique', 'donnees_bloc' => 'co_vendeurs', 'donnees_index' => 0]);
        }

        app(ActesGeneratorService::class)->produireActes($dossier->fresh());
        $this->post("/dossiers/{$dossier->reference}/quittances", ['modele_acte_id' => DocumentsVente::quittances($dossier->fresh())[0]['id']])->assertSessionHasNoErrors();

        $lus = [];
        foreach ($dossier->documents()->with('versionActuelle')->orderBy('nom')->get() as $document) {
            $chemin = Storage::disk('public')->path($document->versionActuelle->chemin_fichier);
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($chemin), $chemin);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            $lus[$document->nom] = explode("\n", html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8'));

            // La mise en forme aussi, pour une comparaison d'avant en après sur le poste.
            if ($sortie = getenv('VENTES_SORTIE')) {
                File::ensureDirectoryExists($sortie);
                file_put_contents($sortie . '/' . md5($this->dataName() . $document->nom) . '.xml', $xml);
            }
        }
        $this->assertGreaterThanOrEqual(3, count($lus));

        $reference = is_file(base_path(self::REFERENCE)) ? json_decode(file_get_contents(base_path(self::REFERENCE)), true) : [];
        if (getenv('VENTES_REFERENCE')) {
            $reference[$this->dataName()] = $lus;
            ksort($reference);
            file_put_contents(base_path(self::REFERENCE), json_encode($reference, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        }

        $this->assertSame($reference[$this->dataName()] ?? null, $lus);
    }
}
