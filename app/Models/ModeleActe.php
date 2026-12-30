<?php

namespace App\Models;

use App\Concerns\HasTypeDocumentLabel;
use App\Enums\VarianteVente;
use App\Support\CheminModele;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ModeleActe extends Model
{
    use HasTypeDocumentLabel;

    protected $table = 'modeles_actes';

    protected $fillable = [
        'nom', 'type_document', 'chemin_fichier',
        'version', 'est_actif', 'applicable_tous', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'est_actif'           => 'boolean',
            'applicable_tous'     => 'boolean',
        ];
    }

    /**
     * Type d'acte **d'origine** du modèle — affichage, groupage, seeders.
     *
     * ⚠️ Ce n'est **pas** ce qui décide de l'applicabilité : un modèle peut servir plusieurs types
     * depuis le 2026-08-11. Voir {@see applicablePour()}, seule source de vérité.
     */
    public function typeActe()
    {
        return $this->belongsTo(TypeActe::class);
    }

    /**
     * Procédures que ce gabarit sert — type d'acte, éventuellement restreint à une variante.
     *
     * Les statuts, la DNSV et le RCCM d'une SARLU servent aussi à une modification de statuts : les
     * rattacher à un seul type obligeait à recharger les mêmes fichiers, puis à maintenir les copies
     * en parallèle. Et au sein d'un même type, tout ne se répète pas — un acte de cession ne sert
     * qu'aux cessions de parts, d'où la **variante** portée par le rattachement.
     */
    public function rattachements()
    {
        return $this->hasMany(ModeleActeRattachement::class);
    }

    /** Types d'actes servis, sans considération de variante — pour l'affichage en liste. */
    public function typesActes()
    {
        return $this->belongsToMany(TypeActe::class, 'modele_acte_rattachements');
    }

    /**
     * Rôles que ce gabarit remplit (`type_document`).
     *
     * Le vocabulaire diffère entre procédures pour un même document : les statuts sont
     * `acte_principal` en création et `statuts_maj` en modification, le RCCM `rccm` puis
     * `declaration_rccm`. Un modèle ne portant qu'un rôle, partager le gabarit ne suffisait pas —
     * constaté sur le RCCM, dont le partage n'avait rien produit. Un gabarit de statuts peut
     * désormais cocher les deux rôles et servir les deux procédures.
     *
     * `type_document` **reste** le rôle principal : affichage, tri, seeders.
     */
    /**
     * @return array<int, string> Les rôles remplis.
     *
     * Mémoïsé : la vue Processus interroge chaque gabarit pour chaque variante, et une requête par
     * appel aurait produit un N+1 sur un écran de configuration.
     */
    public function rolesRemplis(): array
    {
        if ($this->rolesMemo !== null) {
            return $this->rolesMemo;
        }

        $declares = DB::table('modele_acte_roles')
            ->where('modele_acte_id', $this->id)
            ->pluck('type_document')
            ->all();

        // `type_document` en repli : un modèle créé par un appel qui ignore les rôles (seeder,
        // import) doit rester retenu par la génération.
        return $this->rolesMemo = ($declares !== [] ? $declares : array_filter([$this->type_document]));
    }

    /** @var array<int, string>|null */
    private ?array $rolesMemo = null;

    /** Remplace les rôles de ce gabarit. Le premier devient le rôle principal (`type_document`). */
    public function definirRoles(array $typesDocument): void
    {
        $roles = array_values(array_unique(array_filter($typesDocument)));

        DB::table('modele_acte_roles')->where('modele_acte_id', $this->id)->delete();

        if ($roles === []) {
            $this->rolesMemo = null;

            return;
        }

        DB::table('modele_acte_roles')->insert(
            array_map(fn (string $r) => ['modele_acte_id' => $this->id, 'type_document' => $r], $roles),
        );

        if (!in_array($this->type_document, $roles, true)) {
            $this->update(['type_document' => $roles[0]]);
        }

        $this->rolesMemo = $roles;
    }

    public function remplitRole(?string $typeDocument): bool
    {
        return $typeDocument !== null && in_array($typeDocument, $this->rolesRemplis(), true);
    }

    /**
     * Ce gabarit sert-il cette procédure ?
     *
     * « Applicable à tous » couvre tout ; sinon il faut un rattachement au type d'acte dont la
     * variante est libre (`null`) ou égale à celle demandée.
     */
    public function applicablePour(?TypeActe $typeActe, ?string $variante = null): bool
    {
        if (!$typeActe) {
            return false;
        }

        $rattachements = $this->applicable_tous ? collect() : $this->rattachements->where('type_acte_id', $typeActe->id);

        // Des héritiers vendent (2026-12-30) : un modèle écrit pour « toutes » les ventes l'a été avant
        // eux, pour **un** vendeur. Mieux vaut un modèle à téléverser qu'un acte au mauvais vendeur.
        if (VarianteVente::tryFrom((string) $variante)?->vendeurHeritiers() && ! $rattachements->contains('variante', $variante)) {
            return ($this->applicable_tous || $rattachements->contains('variante', null)) && ! $this->decritLeVendeur();
        }

        return $this->applicable_tous || $rattachements->contains(fn (ModeleActeRattachement $r) => $r->couvre($variante));
    }

    /** Actes qui présentent toujours le vendeur, même quand son nom y est écrit sans balise. */
    private const TYPES_AVEC_VENDEUR = ['acte_principal', 'page_garde', 'quittance'];

    private ?bool $vendeurMemo = null;

    /** Ce modèle cite-t-il un vendeur unique ? Dans le doute — fichier absent ou illisible — oui. */
    private function decritLeVendeur(): bool
    {
        return $this->vendeurMemo ??= (function () {
            if (in_array($this->type_document, self::TYPES_AVEC_VENDEUR, true) || ! CheminModele::existe($this->chemin_fichier)) {
                return true;
            }
            $zip = new \ZipArchive;
            if ($zip->open(Storage::disk('local')->path(CheminModele::relatif($this->chemin_fichier))) !== true) {
                return true;
            }
            // Word coupe parfois une balise en morceaux : on lit le texte, pas le XML.
            $texte = strip_tags((string) $zip->getFromName('word/document.xml'));
            $zip->close();

            return $texte === '' || preg_match('/\$\{\s*(pp\.|\/?co_vendeurs)/', $texte) === 1;
        })();
    }

    /**
     * Modèles rattachés à ce type d'acte — filtrage large, en base.
     *
     * La variante n'est **pas** filtrée ici : elle l'est en mémoire par `applicablePour()`, pour que
     * la même règle serve la génération et l'écran de configuration sans être écrite deux fois.
     */
    public function scopePourTypeActe($query, ?int $typeActeId)
    {
        return $query->where(fn ($q) => $q
            ->where('applicable_tous', true)
            ->orWhereHas('rattachements', fn ($qq) => $qq->where('type_acte_id', $typeActeId)));
    }

    /**
     * Formes de société dont un gabarit de constitution porte le nom. Les plus longues d'abord :
     * l'ordre n'importe pas pour la détection (les bornes l'isolent), il importe pour la lecture.
     */
    public const FORMES_CONSTITUTION = ['SARLU', 'SARL', 'SASU', 'SAS', 'SAU', 'SA', 'SNC', 'GIE'];

    /**
     * Formes que ce gabarit désigne, par son **nom** ou son **fichier**.
     *
     * Le fichier compte autant que le nom : le 2026-12-02, l'insertion SARL a été renommée
     * « Insertion au JORG », son fichier remplacé par `insertion-sarlu-balises.docx` et rattachée
     * à huit procédures. Le nom ne désignait plus aucune forme, le fichier si — et toute SAS
     * recevait une insertion qui la déclarait SARLU.
     *
     * Bornes faites à la main et non `\b` : `_` est un caractère de mot, et
     * `INSERTION_SARLU_balises` ne contiendrait alors aucune forme.
     *
     * Le **nom** est lu tel quel, en capitales seulement : « Mainlevée de sa garantie » ne désigne
     * pas une SA. Le **fichier** l'est sans casse, son nom étant passé par `Str::slug()`.
     *
     * @return array<int, string>
     */
    public static function formesDesignees(?string $nom, ?string $cheminFichier): array
    {
        $fichier = mb_strtoupper(pathinfo($cheminFichier ?? '', PATHINFO_FILENAME), 'UTF-8');

        return array_values(array_filter(
            self::FORMES_CONSTITUTION,
            function (string $forme) use ($nom, $fichier) {
                $motif = '/(?<![\p{L}0-9])' . $forme . '(?![\p{L}0-9])/u';

                return preg_match($motif, $nom ?? '') === 1 || preg_match($motif, $fichier) === 1;
            },
        ));
    }

    /**
     * Rattachements de constitution qui servent une forme **autre** que celle du gabarit.
     *
     * Seules les procédures `SOC-<forme>` sont jugées : une modification ou une dissolution sert
     * toutes les formes, et les statuts d'une SARLU y servent légitimement.
     *
     * @param  array<int, string> $codesTypes codes des types d'actes rattachés
     * @return array<int, string> les codes en faute
     */
    public static function rattachementsEtrangers(?string $nom, ?string $cheminFichier, array $codesTypes): array
    {
        $formes = self::formesDesignees($nom, $cheminFichier);

        if ($formes === []) {
            return [];
        }

        return array_values(array_filter($codesTypes, function (string $code) use ($formes) {
            $forme = str_starts_with($code, 'SOC-') ? substr($code, 4) : null;

            return in_array($forme, self::FORMES_CONSTITUTION, true) && ! in_array($forme, $formes, true);
        }));
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActif($query)
    {
        return $query->where('est_actif', true);
    }

}
