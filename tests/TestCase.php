<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Un certificateur actif : exigé à la création d'un dossier depuis le 2026-12-29. */
    protected function certificateurId(): int
    {
        $user = \App\Models\User::factory()->create(['actif' => true]);
        $user->syncRoles([\App\Enums\RoleUtilisateur::Reviseur]);

        return $user->id;
    }
}
