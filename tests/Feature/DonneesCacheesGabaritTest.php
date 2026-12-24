<?php

namespace Tests\Feature;

use App\Support\GabaritWord;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;
use ZipArchive;

/**
 * Un gabarit hérité d'une autre étude cachait les noms, téléphones et e-mails de tiers dans ses
 * variables de document, et chaque acte les emportait (2026-12-23).
 */
class DonneesCacheesGabaritTest extends TestCase
{
    public function test_un_acte_n_emporte_ni_variables_cachees_ni_auteur(): void
    {
        $gabarit = tempnam(sys_get_temp_dir(), 'gab');
        $acte = tempnam(sys_get_temp_dir(), 'act');

        $word = new PhpWord();
        $word->getDocInfo()->setCreator('Auteur Tiers')->setLastModifiedBy('Auteur Tiers')->setTitle('Dossier Tiers')->setCompany('Office Tiers');
        $word->addSection()->addText('Dénomination : ${soc.denomination}');
        $word->save($gabarit);

        $zip = new ZipArchive();
        $zip->open($gabarit);
        $reglages = $zip->getFromName('word/settings.xml');
        $zip->addFromString('word/settings.xml', str_replace(
            '</w:settings>',
            '<w:docVars><w:docVar w:name="#NOMNO" w:val="Me Notaire Tiers"/></w:docVars></w:settings>',
            $reglages,
        ));
        // La miniature d'aperçu : une image de l'acte d'origine (2026-12-24).
        $zip->addFromString('docProps/thumbnail.wmf', 'Client Tiers');
        $relations = $zip->getFromName('_rels/.rels');
        $zip->addFromString('_rels/.rels', str_replace(
            '</Relationships>',
            '<Relationship Id="rIdM" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/thumbnail" Target="docProps/thumbnail.wmf"/></Relationships>',
            $relations,
        ));
        $zip->close();

        $tp = new GabaritWord($gabarit);
        $tp->setValue('soc.denomination', 'EXEMPLE');
        $tp->saveAs($acte);

        $zip->open($acte);
        $tout = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $tout .= $zip->getFromIndex($i);
        }
        $apres = $zip->getFromName('word/settings.xml');
        $relationsApres = $zip->getFromName('_rels/.rels');
        $miniature = $zip->locateName('docProps/thumbnail.wmf');
        $zip->close();
        @unlink($gabarit);
        @unlink($acte);

        $this->assertStringContainsString('EXEMPLE', $tout);
        $this->assertStringNotContainsString('Tiers', $tout);
        $this->assertSame($reglages, $apres, 'Les autres réglages du document ne doivent pas bouger.');
        $this->assertFalse($miniature);
        $this->assertSame($relations, $relationsApres);
    }

    public function test_aucun_modele_du_depot_ne_porte_de_variables_cachees(): void
    {
        $fautifs = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('Documents reçus'), \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (strtolower($f->getExtension()) !== 'docx' || str_starts_with($f->getFilename(), '~$')) {
                continue;
            }
            $zip = new ZipArchive();
            if ($zip->open($f->getPathname()) === true) {
                if (str_contains((string) $zip->getFromName('word/settings.xml'), '<w:docVar ')
                    || str_contains((string) $zip->getFromName('_rels/.rels'), 'thumbnail')) {
                    $fautifs[] = $f->getFilename();
                }
                $zip->close();
            }
        }

        $this->assertSame([], $fautifs, 'Lancer : python tools/nettoyer-donnees-cachees.py <fichiers>');
    }
}
