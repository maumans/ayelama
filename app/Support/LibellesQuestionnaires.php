<?php

namespace App\Support;

/**
 * Les sections et libellés du formulaire, côté serveur.
 *
 * Lus dans un fichier **généré** depuis `questionnaires.js`, seule source : voir
 * `tools/generer-libelles-questionnaires.mjs`. `LibellesQuestionnairesTest` refuse un fichier périmé.
 */
final class LibellesQuestionnaires
{
    private const FICHIER = 'data/libelles-questionnaires.json';

    private static ?array $contenu = null;

    /** @return array<int, array{section: ?string, role: ?string, champs: array<int, array<string, mixed>>}> */
    public static function sections(?string $codeTypeActe): array
    {
        self::$contenu ??= json_decode(file_get_contents(resource_path(self::FICHIER)), true, flags: JSON_THROW_ON_ERROR);

        return self::$contenu['questionnaires'][self::$contenu['codes'][$codeTypeActe] ?? ''] ?? [];
    }

    /**
     * Les réponses, cases à cocher rendues en booléens.
     *
     * Le formulaire part en `FormData` dès qu'il porte un fichier : une case arrive et s'enregistre
     * « 1 » ou « 0 ». Relue telle quelle, « 1 » échoue à `showIf: { equals: true }` — le représentant
     * d'une société disparaissait du questionnaire rouvert, puis de la base à l'enregistrement — et
     * « 0 », vrai en JavaScript, recochait une case décochée. Corrigé **à la lecture** : les
     * questionnaires déjà enregistrés le sont aussi, sans être réécrits.
     *
     * @param  array<string, mixed>  $donnees
     * @return array<string, mixed>
     */
    public static function avecCases(array $donnees, ?string $codeTypeActe): array
    {
        foreach (self::sections($codeTypeActe) as $section) {
            $donnees = self::lireCases($donnees, $section['champs']);
        }

        return $donnees;
    }

    private static function lireCases(array $valeurs, array $champs): array
    {
        foreach ($champs as $champ) {
            $valeur = $valeurs[$champ['id']] ?? null;

            if (isset($champ['champs']) && is_array($valeur)) {
                $valeurs[$champ['id']] = array_map(
                    fn ($ligne) => is_array($ligne) ? self::lireCases($ligne, $champ['champs']) : $ligne,
                    $valeur,
                );
            } elseif (($champ['case'] ?? false) && filled($valeur)) {
                $valeurs[$champ['id']] = filter_var($valeur, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $valeurs;
    }

    /** @return array<string, string> rôle d'une partie ⇒ titre de sa section (« acheteur » ⇒ « Acquéreur ») */
    public static function roles(?string $codeTypeActe): array
    {
        return array_column(
            array_filter(self::sections($codeTypeActe), fn (array $s) => $s['role'] && $s['section']),
            'section',
            'role',
        );
    }
}
