<?php

namespace Tests\Feature;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OrnementsApercuTest extends TestCase
{
    public function test_les_ornements_se_traduisent_sans_toucher_au_texte(): void
    {
        $node = (new ExecutableFinder())->find('node');
        if (! $node) {
            $this->markTestSkipped('Node est absent.');
        }

        $verification = new Process([$node, base_path('tools/verifier-ornements.mjs')]);
        $verification->run();

        $this->assertTrue($verification->isSuccessful(), $verification->getErrorOutput());
    }
}
