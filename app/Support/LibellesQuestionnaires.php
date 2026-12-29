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
