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
    public static function preparer(GabaritWord $gabarit, array $donnees, ?string $code, ?string $type): void
    {
        $gabarit->accorder([
            ...self::attestation($donnees),
            ...self::sigle($donnees),
            ...self::conseil($donnees),
            ...self::requerant($donnees, $code, $type),
            // Le bulletin répétait le mot : « la société dénommée Société KORA ».
            '/la société dénommée (Société )\$\{/u' => '',
            // L'insertion de la SA : une marque d'essai minuscule restée en tête, et la phrase d'une SAU.
            '/^(\*-)$/u' => '',
            ...($code === 'SOC-SA' ? ['/(L’actionnaire unique a) nommé, pour une durée/u' => 'Les actionnaires ont'] : []),
        ]);
    }

    /**
     * « La société prend la dénomination sociale de : KORA en abrégé « K ». » — la rédaction des statuts
     * SAU de l'étude, où le sigle a sa balise. Les autres formes le saisissent, l'écrivent au RCCM, et
     * leurs statuts l'ignoraient.
     *
     * @return array<string, string>
     */
    private static function sigle(array $donnees): array
    {
        $sigle = is_string($donnees['soc.sigle'] ?? null) ? trim($donnees['soc.sigle']) : '';
        if ($sigle === '') {
            return [];
        }

        // Le motif s'arrête au point : un modèle qui a déjà sa balise de sigle n'y répond pas.
        return [
            '/(?:prend la dénomination(?: sociale)? de(?:\s*:)?|La dénomination de la société est|La dénomination sociale est\s*:)\s+\$\{soc\.denomination\}()\./u'
                => " en abrégé «\u{00A0}{$sigle}\u{00A0}»",
        ];
    }

    /**
     * Le procès-verbal du premier conseil et l'acte de dépôt, accordés à la présidence et à la direction
     * générale : le modèle venait d'un conseil présidé par une femme, dirigé par un homme.
     *
     * @return array<string, string>
     */
    private static function conseil(array $donnees): array
    {
        $accord = fn (string $prefixe) => $donnees["{$prefixe}.accord"] ?? null;
        $motifs = [];

        foreach (['pca', 'dg'] as $qui) {
            $e = $accord($qui);
            if ($e === null) {
                continue;
            }
            $nom = '\$\{' . $qui . '\.prenom_nom\}';
            $motifs["/{$nom}, en sa qualité .*? est (investie?) des pouvoirs/u"] = 'investi' . $e;
            $motifs["/{$nom}, en qualité .*?, le Conseil d’Administration (la|le) mandate/u"] = $e ? 'la' : 'le';
            $motifs["/{$nom}, déclare accepter .*? d’une part qu’(elle|il) n’exerce/u"] = $e ? 'elle' : 'il';
            $motifs["/{$nom}, déclare accepter .*? d’autre part, qu’(elle|il) ne cumule/u"] = $e ? 'elle' : 'il';
            $motifs["/{$nom} accepte les fonctions .*? déclare qu’(elle|il) est en conformité/u"] = $e ? 'elle' : 'il';
        }

        // La séance peut être présidée par un autre que le président nommé : son nom est une saisie libre.
        if (isset($donnees['seance.ca_president'])) {
            $e = self::accordDe($donnees['seance.ca_president'], $donnees) ?? '';
            $motifs['/^(La présidente|Le président) constate que/u'] = $e ? 'La présidente' : 'Le président';
        }
        foreach (['ca', 'ag'] as $seance) {
            $e = self::accordDe($donnees["seance.{$seance}_secretaire"] ?? null, $donnees);
            if ($e !== null) {
                $motifs['/\$\{seance\.' . $seance . '_secretaire\}, est (désignée?) secrétaire/u'] = 'désigné' . $e;
            }
        }

        return $motifs;
    }

    /**
     * L'accord d'une personne saisie en clair : par sa civilité si elle est écrite, sinon par la carte
     * d'administrateur, d'actionnaire ou de dirigeant qui porte le même nom. Inconnu, `null`.
     */
    private static function accordDe(mixed $nom, array $donnees): ?string
    {
        if (! is_string($nom) || trim($nom) === '') {
            return null;
        }

        if (preg_match('/^(Madame|Mademoiselle|Mme|Mlle|Monsieur|M\.)\s/u', trim($nom), $m)) {
            return str_starts_with($m[1], 'M') && ! str_starts_with($m[1], 'Mo') && $m[1] !== 'M.' ? 'e' : '';
        }

        $mots = fn (string $texte) => array_filter(explode(' ', Normalisation::comparable($texte)));
        $cherche = $mots($nom);

        foreach (['administrateurs', 'dirigeants', 'actionnaires'] as $bloc) {
            foreach (is_array($donnees[$bloc] ?? null) ? $donnees[$bloc] : [] as $ligne) {
                $connu = is_array($ligne) ? $mots((string) ($ligne['prenom_nom'] ?? $ligne['nom'] ?? '')) : [];
                if ($connu !== [] && array_diff($connu, $cherche) === [] && array_diff($cherche, $connu) === []) {
                    return VariantesRedaction::personne((string) ($ligne['civilite'] ?? ''))['accord'] ?? null;
                }
            }
        }

        return null;
    }

    /**
     * Le requérant, accordé : « LAQUELLE requérante ». Le terme **défini** par l'acte (« LE REQUÉRANT »
     * entre guillemets, et sous les signatures) reste celui de l'étude.
     *
     * @return array<string, string>
     */
    private static function requerant(array $donnees, ?string $code, ?string $type): array
    {
        // Les statuts d'une SAU font comparaître l'actionnaire unique, non le porteur de pièces.
        $unique = $code === 'SOC-SAU' && $type === 'statuts';
        // Celui d'une succursale est saisi dans la carte du gérant : son modèle écrit « dénommé${ger.accord} ».
        $qui    = match (true) { $unique => 'comparant', $code === 'SOC-SUC' => 'ger', default => 'requerant' };
        $femme  = ($donnees["{$qui}.accord"] ?? '') === 'e';

        $motifs = [
            // Fautif quel que soit le requérant.
            '/, (ladite requérante requière), par les présentes/u' => $femme ? 'ladite requérante requiert' : 'ledit requérant requiert',
        ];

        if ($unique && ($donnees['comparant.actionnaire_accord'] ?? '') === 'e') {
            $motifs['/^(LEQUEL), conformément/u'] = 'LAQUELLE';
        }

        if ($femme && in_array($code, ['SOC-SA', 'SOC-SAU', 'SOC-SUC'], true)) {
            foreach ([
                'LEQUEL requérant' => 'LAQUELLE requérante', 'LEQUEL Requérant' => 'LAQUELLE Requérante', 'lequel Requérant' => 'laquelle Requérante',
                'LEDIT requérant'  => 'LADITE requérante', 'ledit requérant' => 'ladite requérante', 'Ledit Requérant' => 'Ladite Requérante',
                'ledit comparant'  => 'ladite comparante',
            ] as $avant => $apres) {
                $motifs["/\b({$avant})\b(?!e)/u"] = $apres;
            }
            $motifs['/\b(le\s+requérant) a certifié/u'] = 'la requérante';
            $motifs['/(?:^|: )(Le requérant)(?=,| a[, ])/u'] = 'La requérante';
        }

        return $motifs;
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
