<?php

namespace App\Support;

/**
 * Les phrases que les modèles de société écrivent en dur et qui ne valent que pour le dossier dont ils
 * viennent (contrôle du 29 décembre 2026).
 *
 * Corrigées au **remplissage** : les fichiers Word de l'étude ne changent pas, ni leur mise en forme, et
 * un modèle qu'elle remplacerait par une version juste n'est plus retouché, faute de passage à corriger.
 */
final class RetouchesSociete
{
    /** @param array<string, mixed> $donnees le questionnaire et ses dérivées */
    public static function preparer(GabaritWord $gabarit, array $donnees): void
    {
        $gabarit->accorder(self::attestation($donnees));
    }

    /**
     * L'attestation de dépôt certifiait le capital **entier** et sa « libération totale », même versé à
     * moitié (SOC-2026-0017). Seule la SAU avait un modèle qui distingue ; la phrase est la même dans les
     * cinq autres. Sans montant libéré saisi, rien ne change : le capital est alors réputé versé.
     *
     * @return array<string, string>
     */
    private static function attestation(array $donnees): array
    {
        $capital = VariantesRedaction::nombre($donnees['soc.capital_chiffres'] ?? null);
        $libere  = VariantesRedaction::nombre($donnees['soc.capital_libere_chiffres'] ?? null);

        if ($capital === null || $libere === null || $libere <= 0 || $libere >= $capital) {
            return [];
        }

        return [
            '/reçu en dépôt la somme de \$\{soc\.(capital)_lettres\}/u'                                     => 'capital_libere',
            '/reçu en dépôt la somme de \$\{soc\.capital_libere_lettres\} \(\$\{soc\.(capital)_chiffres\}\)/u' => 'capital_libere',
            '/représente la libération (totale) du Capital Social/u'                                         => 'partielle',
        ];
    }
}
