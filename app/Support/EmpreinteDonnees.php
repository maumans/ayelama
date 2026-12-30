<?php

namespace App\Support;

/**
 * Quelles réponses ont changé depuis qu'un acte a été déposé ? (2026-12-30)
 *
 * On compare des empreintes par champ, posées sur la version ({@see \App\Models\DocumentVersion}) : tout
 * chemin qui modifie le questionnaire est couvert — formulaire, fiche client, retour de formalité — et
 * une réponse remise à sa valeur d'origine éteint l'alerte d'elle-même.
 *
 * L'application ne sait pas lire un acte rédigé par l'étude : **toute** réponse changée est signalée,
 * et nommée, sauf ce qu'aucun acte n'imprime. Une alerte de trop se lève d'un clic ; une alerte
 * manquante laisse signer une ancienne adresse.
 */
final class EmpreinteDonnees
{
    /** Contacts et liens internes : jamais écrits dans un acte. */
    private const HORS_ACTE = ['telephone', 'email', 'partie_id', 'client_id', 'cle_locale', 'representant_id', 'representant_client_id'];

    /** L'assemblée est relatée par son procès-verbal, pas par les statuts. */
    private const HORS_STATUTS = ['ag.'];

    /** @return array<string, string> champ => empreinte, champs vides omis */
    public static function de(?array $donnees): array
    {
        $empreintes = [];
        foreach ($donnees ?? [] as $cle => $valeur) {
            if (self::horsActe((string) $cle)) {
                continue;
            }
            $valeur = self::normaliser($valeur);
            if ($valeur !== null) {
                $empreintes[(string) $cle] = substr(md5(json_encode($valeur, JSON_UNESCAPED_UNICODE)), 0, 12);
            }
        }
        ksort($empreintes);

        return $empreintes;
    }

    /** @return array<int, string> les champs ajoutés, modifiés ou vidés */
    public static function changements(array $avant, ?array $donnees, ?string $categorie = null): array
    {
        $apres = self::de($donnees);
        $cles  = array_keys(array_diff_assoc($avant, $apres) + array_diff_assoc($apres, $avant));

        return array_values(array_filter($cles, fn (string $cle) => ! ($categorie === 'statuts_maj'
            && array_filter(self::HORS_STATUTS, fn (string $p) => str_starts_with($cle, $p)) !== [])));
    }

    private static function horsActe(string $cle): bool
    {
        $nom = str_contains($cle, '.') ? substr($cle, strrpos($cle, '.') + 1) : $cle;

        return str_starts_with($nom, '_') || in_array(preg_replace('/^repr_/', '', $nom), self::HORS_ACTE, true);
    }

    /** Vide, `false` et « 0 » ne font qu'un : le même champ revient sous les trois formes d'un écran à l'autre. */
    private static function normaliser(mixed $valeur): mixed
    {
        if (is_array($valeur)) {
            $propre = [];
            foreach ($valeur as $cle => $v) {
                $v = is_string($cle) && self::horsActe($cle) ? null : self::normaliser($v);
                if ($v !== null) {
                    $propre[$cle] = $v;
                }
            }
            if (! array_is_list($valeur)) {
                ksort($propre);
            }

            return $propre === [] ? null : $propre;
        }

        $texte = is_bool($valeur) ? ($valeur ? '1' : '') : trim((string) $valeur);

        return $texte === '' || $texte === '0' ? null : $texte;
    }
}
