<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalActivite extends Model
{
    protected $table = 'journal_activites';

    public $timestamps = false;

    protected $fillable = ['dossier_id', 'user_id', 'action', 'type', 'meta'];

    /** Largeur de la colonne `action` (varchar). MySQL refuse au-delà ; SQLite, donc les tests, non. */
    public const LONGUEUR_ACTION = 255;

    /**
     * Une phrase trop longue est abrégée, son texte entier passant dans `meta.action_complete`.
     *
     * L'historique raconte un travail, il ne doit jamais l'interrompre : en production, la DNSV de
     * SOC-2026-0015 avait 18 champs vides, la phrase dépassait 255 caractères, et toute la
     * génération tombait en erreur 500 (2026-12-24). Réglé ici et non chez les appelants : ils sont
     * des dizaines à composer leur phrase avec un nom d'acte, une liste ou un message d'erreur.
     */
    protected static function booted(): void
    {
        static::saving(function (self $entree) {
            $action = (string) $entree->action;
            if (mb_strlen($action) > self::LONGUEUR_ACTION) {
                $entree->meta = ($entree->meta ?? []) + ['action_complete' => $action];
                $entree->action = mb_substr($action, 0, self::LONGUEUR_ACTION - 1) . '…';
            }
        });
    }

    protected function casts(): array
    {
        return [
            'meta'       => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function dossier()
    {
        return $this->belongsTo(Dossier::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Consigne un fait. **Ne lève jamais** : l'historique raconte un travail, il ne l'interrompt pas.
     *
     * La longueur de `action` est réglée plus haut ; ceci couvre le reste (table verrouillée, valeur
     * refusée par la base). L'échec part au journal technique, et l'entrée est rendue non
     * enregistrée (`exists` faux). Hors transaction ouverte par l'appelant, rien d'autre n'est perdu.
     */
    public static function enregistrer(
        Dossier $dossier,
        string $action,
        string $type = 'note',
        array $meta = [],
        ?User $user = null
    ): self {
        $entree = new self([
            'dossier_id' => $dossier->id,
            'user_id'    => $user?->id ?? auth()->id(),
            'action'     => $action,
            'type'       => $type,
            'meta'       => $meta,
        ]);
        $entree->created_at = now();

        try {
            $entree->save();
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
        }

        return $entree;
    }
}
