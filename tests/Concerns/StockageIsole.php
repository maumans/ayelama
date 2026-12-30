<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Un stockage propre au test. Le générateur d'actes écrit dans `storage_path('app/public/documents')`
 * sans passer par `Storage` : `Storage::fake()` ne l'arrête pas. Un test dont les dossiers portent de
 * vraies références (« VTE-2026-0001 ») écrirait donc parmi les documents du poste, puis les effacerait.
 */
trait StockageIsole
{
    /** Nom court : les chemins des actes approchent déjà la limite de 260 caractères de Windows. */
    private string $espaceDeTest;

    protected function isolerLeStockage(): void
    {
        $this->espaceDeTest = storage_path('framework/testing/i' . substr(uniqid(), -7) . getenv('TEST_TOKEN'));
        File::ensureDirectoryExists($this->espaceDeTest . '/app/public');
        $this->app->useStoragePath($this->espaceDeTest);
        config(['filesystems.disks.public.root' => $this->espaceDeTest . '/app/public']);
        Storage::forgetDisk('public');
        Storage::fake('local');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->espaceDeTest));
    }
}
