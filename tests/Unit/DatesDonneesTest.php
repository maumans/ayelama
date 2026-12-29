<?php

namespace Tests\Unit;

use App\Support\DatesDonnees;
use PHPUnit\Framework\TestCase;

class DatesDonneesTest extends TestCase
{
    public function test_une_date_iso_devient_francaise_a_toute_profondeur(): void
    {
        $this->assertSame(
            ['pp.date_naissance' => '15/03/1985', 'associes' => [['date_naissance' => '01/04/1990', 'parts' => 10]]],
            DatesDonnees::normaliser(['pp.date_naissance' => '1985-03-15', 'associes' => [['date_naissance' => '1990-04-01', 'parts' => 10]]]),
        );
    }

    public function test_le_reste_ne_bouge_pas(): void
    {
        // Jour et mois restent à leur place, une date impossible n'est pas « corrigée », un
        // horodatage et un numéro ne sont pas des dates saisies.
        foreach (['04/01/1985', '2026-02-30', '1985-03-15T00:00:00.000000Z', 'TF-2018-04', ''] as $valeur) {
            $this->assertSame($valeur, DatesDonnees::francaise($valeur));
        }
    }
}
