<?php

namespace Tests\Feature;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Le serveur imprime les libellés du formulaire depuis un fichier généré : il ne doit pas vieillir. */
class LibellesQuestionnairesTest extends TestCase
{
    public function test_le_fichier_des_libelles_suit_les_questionnaires(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if (! $node) {
            $this->markTestSkipped('Node est absent : le fichier des libellés ne peut pas être comparé aux questionnaires.');
        }

        $verification = new Process([$node, base_path('tools/generer-libelles-questionnaires.mjs'), '--verifier']);
        $verification->run();

        $this->assertTrue($verification->isSuccessful(), $verification->getErrorOutput());
    }
}
