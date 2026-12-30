<?php

namespace App\Models;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;

/**
 * Document/pièce polymorphe (Dossier, Formalite, Partie ou Societe) — remplace les anciens
 * modèles Document et FormalitePiece, unifiés pour partager le même mécanisme de
 * versionnage (document_versions) plutôt que d'écraser silencieusement un fichier
 * à chaque régénération/ré-upload. Voir le plan GED.
 *
 * ⚠️ `Societe` (2026-08-11) est le seul rattachement qui **n'appartienne pas à un dossier** : les
 * pièces constitutives d'une société vivent au registre et servent à toutes ses modifications
 * successives. D'où `sujetAutorisation()` et `estPieceDeRegistre()` ci-dessous.
 */
class DocumentFichier extends Model
{
    use \App\Concerns\HasTypeDocumentLabel;

    /** Ce modèle nomme `categorie` ce que les modèles d'actes nomment `type_document`. */
    protected function champTypeDocument(): string
    {
        return 'categorie';
    }

    protected $fillable = [
        'documentable_type', 'documentable_id', 'nom', 'categorie', 'statut', 'modele_acte_id',
        'est_requis', 'est_fourni', 'au_depot', 'version_actuelle_id',
        'edite_par_id', 'edite_at', 'created_by_id',
        'est_signe_cachete', 'signe_cachete_at', 'signe_cachete_par_id',
        // Accord client (R23) : papier ou écran, qui a signé, et sur quel contenu.
        'mode_signature', 'signataire', 'empreinte_questionnaire',
        // Statuts mis à jour : les articles à reprendre à la main (App\Support\StatutsMisAJour).
        'articles_a_reprendre', 'articles_repris_at', 'articles_repris_par_id',
    ];

    protected function casts(): array
    {
        return [
            'est_requis'        => 'boolean',
            'est_fourni'        => 'boolean',
            'au_depot'          => 'boolean', // pièce de formalité demandée au dépôt, et non au retour
            'edite_at'          => 'datetime',
            'est_signe_cachete' => 'boolean',
            'numero_etude_appose' => 'boolean',
            'signe_cachete_at'  => 'datetime',
            'articles_a_reprendre' => 'array',
            'articles_repris_at'   => 'datetime',
            // Détaché d'un propriétaire disparu (décision #188, App\Support\DocumentsOrphelins).
            'detache_le'        => 'datetime',
        ];
    }

    /** Articles que l'étude n'a pas encore confirmé avoir repris. @return array<int, array> */
    public function articlesEnAttente(): array
    {
        return $this->articles_repris_at ? [] : ($this->articles_a_reprendre ?? []);
    }

    /** Documents joints qui ne reprennent pas le questionnaire : rien à y vérifier quand il change. */
    private const SANS_REPONSES = ['accord_client', 'annexe', 'procedure', 'lettre', 'recepisse', 'procuration'];

    /**
     * L'acte en place est-il celui de l'étude — déposé, ou rappelé d'une version antérieure ? Il n'est
     * alors **jamais** refait d'office : SOC-2026-0021 a vu ses statuts corrigés (v5) remplacés par
     * l'ancien texte (v6) au premier enregistrement du questionnaire (2026-12-30).
     */
    public function deposeALaMain(): bool
    {
        return $this->documentable_type === Dossier::class && (bool) $this->versionActuelle?->estDeposee();
    }

    /**
     * Les réponses changées depuis que l'étude a déposé cet acte. `null` : on ne sait pas lesquelles
     * (version rappelée d'avant l'empreinte), il faut tout relire.
     *
     * @return array<int, string>|null
     */
    public function reponsesChangees(): ?array
    {
        $empreinte = $this->versionActuelle?->empreinte_donnees;
        if (! $this->deposeALaMain() || $this->est_signe_cachete || $empreinte === null
            || in_array($this->categorie, self::SANS_REPONSES, true)) {
            return [];
        }

        // Relu en base : le dossier porté par ce document peut dater d'avant l'enregistrement.
        return $empreinte === []
            ? null
            : \App\Support\EmpreinteDonnees::changements(
                $empreinte, Questionnaire::firstWhere('dossier_id', $this->documentable_id)?->donnees, $this->categorie,
            );
    }

    public function aVerifier(): bool
    {
        return $this->reponsesChangees() !== [];
    }

    /** L'étude a relu l'acte : il vaut pour les réponses d'aujourd'hui. */
    public function marquerVerifie(): void
    {
        $this->versionActuelle?->update(['empreinte_donnees' => $this->empreinteDuJour()]);
    }

    private function empreinteDuJour(): ?array
    {
        $donnees = $this->documentable_type === Dossier::class
            ? Questionnaire::firstWhere('dossier_id', $this->documentable_id)?->donnees
            : null;

        return $donnees === null ? null : (\App\Support\EmpreinteDonnees::de($donnees) ?: null);
    }

    /**
     * Acte de l'application resté sans fichier faute de modèle — ou portant encore l'ancien document de
     * remplacement ({@see DocumentVersion::SOURCE_VIERGE}).
     */
    public function attendSonModele(): bool
    {
        return $this->versionActuelle
            ? $this->versionActuelle->source === DocumentVersion::SOURCE_VIERGE
            : $this->documentable_type === Dossier::class && $this->categorie !== 'accord_client';
    }

    public function documentable()
    {
        return $this->morphTo();
    }

    /**
     * Le Dossier dont dépend ce document, quel que soit son documentable réel — utilisé
     * pour autoriser les actions génériques (téléchargement, suppression, historique)
     * de la même façon pour un acte de dossier, une pièce de formalité ou une pièce
     * de partie, sans dupliquer trois fois la logique d'autorisation.
     */
    public function dossierGouvernant(): ?Dossier
    {
        return match (true) {
            $this->documentable instanceof Dossier   => $this->documentable,
            $this->documentable instanceof Formalite => $this->documentable->dossier,
            $this->documentable instanceof Partie    => $this->documentable->dossier,
            // Une pièce de registre (Societe) n'a pas de dossier gouvernant : elle en sert
            // plusieurs. Voir sujetAutorisation().
            default => null,
        };
    }

    /**
     * Objet sur lequel s'autorise l'accès à ce document.
     *
     * Le dossier gouvernant dans le cas général — mais une **pièce constitutive de société**
     * (statuts d'origine, RCCM d'une société que l'étude n'a pas constituée) n'est gouvernée par
     * aucun dossier : elle appartient au registre et sert à tous les dossiers de cette société.
     * `dossierGouvernant()` retourne donc `null` pour elle, et autoriser sur `null` produirait une
     * erreur opaque.
     *
     * `DossierPolicy::view` et `SocietePolicy::view` existent tous deux : les méthodes de lecture de
     * DocumentController passent par ici et fonctionnent pour les deux familles sans branche.
     */
    public function sujetAutorisation(): Dossier|Societe|null
    {
        return $this->dossierGouvernant()
            ?? ($this->documentable instanceof Societe ? $this->documentable : null);
    }

    /**
     * Cette pièce appartient-elle au registre des sociétés plutôt qu'à un dossier ?
     *
     * Les actions mutantes de DocumentController (édition, régénération, suppression, dépôt d'une
     * version signée) sont conçues pour des documents de dossier ; une pièce de registre se gère
     * depuis la société, avec l'autorisation correspondante.
     */
    public function estPieceDeRegistre(): bool
    {
        return $this->documentable instanceof Societe;
    }

    public function versions()
    {
        return $this->hasMany(DocumentVersion::class)->orderBy('numero');
    }

    /** Les versions antérieures que l'on peut faire revenir : un vrai fichier, encore là. */
    public function versionsRecuperables(): \Illuminate\Support\Collection
    {
        return $this->versions
            ->filter(fn (DocumentVersion $v) => $v->id !== $this->version_actuelle_id
                && ! in_array($v->source, [DocumentVersion::SOURCE_VIERGE, 'signe_cachete'], true)
                && $v->chemin_fichier && Storage::disk('public')->exists($v->chemin_fichier))
            ->sortByDesc('numero')->values();
    }

    public function versionActuelle()
    {
        return $this->belongsTo(DocumentVersion::class, 'version_actuelle_id');
    }

    public function editePar()
    {
        return $this->belongsTo(User::class, 'edite_par_id');
    }

    public function creePar()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /** La personne dont le numéro de l'étude porte les initiales — voir App\Services\NumerotationActes. */
    public function numeroEtudePar()
    {
        return $this->belongsTo(User::class, 'numero_etude_user_id');
    }

    public function signeCachetePar()
    {
        return $this->belongsTo(User::class, 'signe_cachete_par_id');
    }

    /**
     * Ajoute une nouvelle version (upload manuel ou fichier déjà généré/stocké) sans
     * jamais supprimer les précédentes — élimine à la fois la duplication qui existait
     * entre DocumentController et FormaliteController, et le problème des fichiers
     * orphelins laissés par chaque régénération avant cette unification.
     *
     * @param UploadedFile|string $fichier Fichier téléversé, ou chemin déjà stocké sur le disque 'public'
     * @param string $dossierStockage Sous-dossier cible sur le disque 'public' (ex. "documents/{reference}")
     */
    public function nouvelleVersion(UploadedFile|string $fichier, string $dossierStockage, array $meta = []): DocumentVersion
    {
        $numero = ($this->versions()->max('numero') ?? 0) + 1;
        $userId = $meta['cree_par_id'] ?? auth()->id();

        if ($fichier instanceof UploadedFile) {
            $ext        = $fichier->extension();
            $nomFichier = Str::slug(pathinfo($this->nom, PATHINFO_FILENAME)) . '_v' . $numero . ($ext ? '.' . $ext : '');
            $chemin     = $fichier->storeAs($dossierStockage, $nomFichier, 'public');

            $donneesVersion = [
                'chemin_fichier' => $chemin,
                'nom_original'   => $fichier->getClientOriginalName(),
                'mime_type'      => $fichier->getClientMimeType(),
                'taille_octets'  => $fichier->getSize(),
                'source'         => $meta['source'] ?? 'upload',
            ];
        } else {
            // Chemin déjà stocké sur le disque 'public' (ex: document généré par ActesGeneratorService)
            $donneesVersion = [
                'chemin_fichier' => $fichier,
                'nom_original'   => $meta['nom_original'] ?? basename($fichier),
                'mime_type'      => $meta['mime_type'] ?? null,
                'taille_octets'  => $meta['taille_octets'] ?? (Storage::disk('public')->exists($fichier) ? Storage::disk('public')->size($fichier) : null),
                'source'         => $meta['source'] ?? 'genere',
            ];
        }

        // Le fichier d'un acte porte le numéro de cet acte, et aucun autre — quelle que soit la porte
        // d'entrée : régénération, correction redéposée, statuts tirés d'un autre dossier (décision
        // #198). Avant l'empreinte, qui doit être celle du fichier servi. Un exemplaire signé et
        // cacheté n'est jamais modifié.
        if ($this->documentable_type === Dossier::class && $donneesVersion['source'] !== 'signe_cachete'
            && $this->categorie !== 'accord_client') {
            $absolu = Storage::disk('public')->path($donneesVersion['chemin_fichier']);
            $this->numero_etude_appose = \App\Support\NumeroSurActe::accorder($absolu, $this->numero_etude);
            if (is_file($absolu)) {
                clearstatcache(true, $absolu);
                $donneesVersion['taille_octets'] = filesize($absolu);
            }
        }

        $donneesVersion['hash_sha256'] = self::hasherFichier($donneesVersion['chemin_fichier']);

        $version = $this->versions()->create([
            ...$donneesVersion, 'numero' => $numero, 'cree_par_id' => $userId, 'champs_vides' => ($meta['champs_vides'] ?? null) ?: null,
            'empreinte_donnees' => array_key_exists('empreinte_donnees', $meta) ? $meta['empreinte_donnees'] : $this->empreinteDuJour(),
        ]);

        $this->update([
            'version_actuelle_id' => $version->id,
            'est_fourni'          => true,
            'edite_par_id'        => $userId,
            'edite_at'            => now(),
        ]);

        return $version;
    }

    /**
     * Empreinte SHA-256 du fichier stocké — permet de vérifier après coup qu'un
     * téléchargement correspond bien à ce qui a été enregistré (valeur probatoire,
     * utile en particulier pour les versions signées/cachetées).
     */
    private static function hasherFichier(string $chemin): ?string
    {
        return Storage::disk('public')->exists($chemin)
            ? hash_file('sha256', Storage::disk('public')->path($chemin))
            : null;
    }

    public function supprimerAvecFichiers(): void
    {
        foreach ($this->versions as $version) {
            if ($version->chemin_fichier) {
                Storage::disk('public')->delete($version->chemin_fichier);
            }
        }

        $this->delete();
    }
}
