<?php

namespace App\Console\Commands;

use App\Services\Anmat\AnmatImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportAnmatCommand extends Command
{
    protected $signature = 'anmat:import
        {--gluten-free : Solo el Listado Integrado de alimentos libres de gluten}
        {--recalls : Solo los retiros de alimentos}
        {--file= : Importar desde un archivo local (.xlsx del listado o .html de retiros)}';

    protected $description = 'Importa de ANMAT el listado de alimentos libres de gluten y los retiros de alimentos';

    public function handle(AnmatImporter $importer): int
    {
        $onlyGlutenFree = (bool) $this->option('gluten-free');
        $onlyRecalls = (bool) $this->option('recalls');
        $file = $this->option('file');
        $contents = $file ? file_get_contents($file) : null;
        $ok = true;

        if (! $onlyRecalls) {
            $ok = $this->runImport('Listado ALG', fn () => $importer->importGlutenFree($contents && str_ends_with($file, '.xlsx') ? $contents : null)) && $ok;
        }
        if (! $onlyGlutenFree) {
            $ok = $this->runImport('Retiros', fn () => $importer->importRecalls($contents && str_ends_with($file, '.html') ? $contents : null)) && $ok;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function runImport(string $label, callable $import): bool
    {
        try {
            $this->info($label.': '.json_encode($import()));

            return true;
        } catch (Throwable $e) {
            report($e);
            $this->error($label.': '.mb_substr($e->getMessage(), 0, 300));

            return false;
        }
    }
}
