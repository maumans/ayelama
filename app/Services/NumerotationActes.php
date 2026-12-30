<?php

namespace App\Services;

use App\Models\DocumentFichier;
use App\Models\Dossier;
use App\Models\JournalActivite;
use App\Models\User;
use App\Support\NumeroSurActe;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Le numéro de l'étude — `MAB/2026/0001` : qui a généré l'acte, l'année, son rang (décision #198).
 *
 * Arbitré par l'étude le 2026-12-23 : les initiales sont celles de la personne qui a **généré**
 * l'acte ; le compteur repart chaque **année** ; le mois, présent dans la première demande, est
 * retiré ; les dossiers déjà aux Formalités ou au-delà ne sont pas repris.
 *
 * Attribué et apposé à l'entrée aux Formalités, jamais avant. Une fois attribué il ne bouge plus :
 * un retour en arrière suivi d'un nouveau passage le retrouve, et une régénération le réécrit
 * (`DocumentFichier::nouvelleVersion()`).
 *
 * Distinct de `reference_acte` (`AB/NAK/SOC-2026-0005/01`), qui situe l'acte **dans son dossier** et
 * qu'aucun gabarit d'acte n'imprime (mesuré le 2026-12-23) : l'un ne remplace pas l'autre.
 */
class NumerotationActes
{
    /**
     * Documents d'un dossier qui ne sont pas des actes de l'étude. Déclaré ici seulement. Une liste
     * d'exclusion : un type d'acte ajouté demain sera numéroté sans qu'on y pense.
     */
    public const CATEGORIES_NON_ACTES = [
        'accord_client', 'page_garde', 'annexe', 'procedure', 'lettre', 'recepisse', 'note_frais', 'bordereau',
        // Deux lettres, sous leur type propre depuis le module Vente.
        'preavis', 'notification_locataire',
    ];

    /** Les actes du dossier qui ont un fichier. */
    public function actes(Dossier $dossier): Collection
    {
        return $dossier->documents()
            ->whereNotIn('categorie', self::CATEGORIES_NON_ACTES)
            ->whereNotNull('version_actuelle_id')
            ->with(['versions', 'versionActuelle'])
            ->get();
    }

    /**
     * Qui a généré cet acte : l'auteur de sa **première** version. Une régénération par un collègue
     * n'en change pas. `created_by_id` n'est rempli que pour un document ajouté à la main ; à défaut
     * de l'un et de l'autre (génération en ligne de commande), le rédacteur du dossier.
     */
    public function auteur(DocumentFichier $acte, Dossier $dossier): ?User
    {
        $id = $acte->versions->first()?->cree_par_id ?? $acte->created_by_id ?? $dossier->redacteur_id;

        return $id ? User::find($id) : null;
    }

    /**
     * Ce qui empêche de numéroter : des auteurs sans initiales. On ne les déduit pas du nom — deux
     * personnes pourraient alors porter les mêmes, et un numéro apposé ne se reprend pas.
     *
     * @return array<string, string[]>
     */
    public function anomalies(Dossier $dossier): array
    {
        if ($dossier->est_test) {
            return []; // « TEST/2026/0001 » ne porte les initiales de personne.
        }

        $noms = $this->actes($dossier)
            ->whereNull('numero_etude')
            ->map(fn (DocumentFichier $acte) => $this->auteur($acte, $dossier))
            ->filter(fn (?User $auteur) => $auteur && $auteur->initialesSaisies() === null)
            ->pluck('name')->unique()->values();

        return $noms->isEmpty() ? [] : ['initiales' => [
            'Initiales à renseigner pour numéroter les actes : ' . $noms->implode(', ')
            . '. Un administrateur les saisit dans Paramètres > Utilisateurs.',
        ]];
    }

    /** Donne un numéro aux actes qui n'en ont pas. */
    public function attribuer(Dossier $dossier, ?User $user = null): int
    {
        $attribues = [];

        foreach ($this->actes($dossier)->whereNull('numero_etude') as $acte) {
            $auteur = $this->auteur($acte, $dossier);
            if ($auteur && $numero = $dossier->est_test ? $this->attribuerUnDeTest($acte) : $this->attribuerUn($acte, $auteur)) {
                $attribues[$acte->nom] = $numero;
            }
        }

        if ($attribues) {
            JournalActivite::enregistrer(
                $dossier,
                // `action` tient en 255 caractères ; la liste complète est dans `meta`.
                Str::limit(count($attribues) . ' acte(s) numéroté(s) : ' . implode(', ', $attribues), 240),
                'etape',
                ['numeros' => $attribues],
                $user,
            );
        }

        return count($attribues);
    }

    /**
     * Une transaction **par acte** : courte, elle ne tient qu'un compteur à la fois, et deux dossiers
     * numérotés en même temps ne peuvent pas s'attendre mutuellement.
     */
    private function attribuerUn(DocumentFichier $acte, User $auteur): ?string
    {
        return DB::transaction(function () use ($acte, $auteur) {
            // Relu sous verrou : deux clics simultanés sur « Avancer » ne donnent qu'un numéro.
            $verrouille = DocumentFichier::lockForUpdate()->find($acte->id);
            if (! $verrouille || $verrouille->numero_etude !== null) {
                return null;
            }

            $annee = now()->year;
            $cle   = ['user_id' => $auteur->id, 'annee' => $annee];
            DB::table('compteurs_actes')->insertOrIgnore([...$cle, 'dernier' => 0]);
            $rang = DB::table('compteurs_actes')->where($cle)->lockForUpdate()->value('dernier') + 1;
            DB::table('compteurs_actes')->where($cle)->update(['dernier' => $rang]);

            $numero = sprintf('%s/%d/%04d', $auteur->initialesSaisies(), $annee, $rang);
            $verrouille->forceFill([
                'numero_etude'         => $numero,
                'numero_etude_user_id' => $auteur->id,
                'numero_etude_annee'   => $annee,
            ])->save();

            return $numero;
        }, 3);
    }

    /**
     * Dossier de test : une suite à part, « TEST/2026/0001 », sans toucher à `compteurs_actes`. Aucun
     * auteur n'est retenu : l'écran des utilisateurs compte les actes de chacun d'après lui.
     */
    private function attribuerUnDeTest(DocumentFichier $acte): ?string
    {
        return DB::transaction(function () use ($acte) {
            $verrouille = DocumentFichier::lockForUpdate()->find($acte->id);
            if (! $verrouille || $verrouille->numero_etude !== null) {
                return null;
            }

            $debut = 'TEST/' . now()->year . '/';
            $rang  = 1 + (int) DocumentFichier::where('numero_etude', 'like', "{$debut}%")->lockForUpdate()->pluck('numero_etude')
                ->map(fn (string $n) => (int) substr($n, strlen($debut)))->max();
            $verrouille->forceFill(['numero_etude' => sprintf('%s%04d', $debut, $rang)])->save();

            return $verrouille->numero_etude;
        }, 3);
    }

    /**
     * Écrit le numéro sur les actes, dans une **nouvelle version** : la précédente reste intacte.
     *
     * Un document signé/cacheté n'est jamais modifié, ni un PDF ou un scan. Le numéro leur est
     * attribué quand même, et le journal nomme ceux où il reste à porter à la main.
     */
    public function apposer(Dossier $dossier, ?User $user = null): void
    {
        $aLaMain = [];

        foreach ($this->actes($dossier)->whereNotNull('numero_etude')->where('numero_etude_appose', false) as $acte) {
            if ($acte->est_signe_cachete || ! $this->apposerUn($acte, $user)) {
                $aLaMain[$acte->nom] = $acte->numero_etude;
            }
        }

        if ($aLaMain) {
            JournalActivite::enregistrer(
                $dossier,
                Str::limit('Numéro à porter à la main (PDF, scan ou acte signé) : '
                    . collect($aLaMain)->map(fn ($numero, $nom) => "{$nom} — {$numero}")->implode(' ; '), 240),
                'etape',
                ['numeros_a_la_main' => $aLaMain],
                $user,
            );
        }
    }

    private function apposerUn(DocumentFichier $acte, ?User $user): bool
    {
        $disque   = Storage::disk('public');
        $actuelle = $acte->versionActuelle;
        $source   = $actuelle->chemin_fichier;

        if (! $source || ! $disque->exists($source)) {
            return false;
        }

        $infos = pathinfo($source);
        $cible = $infos['dirname'] . '/' . $infos['filename'] . '_' . Str::slug(str_replace('/', '-', $acte->numero_etude))
            . '.' . ($infos['extension'] ?? '');
        $disque->copy($source, $cible);

        if (! NumeroSurActe::accorder($disque->path($cible), $acte->numero_etude)) {
            $disque->delete($cible);

            return false;
        }

        // `source` est reprise de la version numérotée : poser un numéro n'est pas une retouche, et
        // `Societe::estGenerationBrute()` lit ce champ pour savoir si le clerc a repris les statuts.
        $acte->nouvelleVersion($cible, $infos['dirname'], [
            'source'       => $actuelle->source,
            'nom_original' => $actuelle->nom_original,
            'mime_type'    => $actuelle->mime_type,
            'cree_par_id'  => $user?->id,
            'champs_vides' => $actuelle->champs_vides,
            'empreinte_donnees' => $actuelle->empreinte_donnees,
        ]);

        return true;
    }
}
