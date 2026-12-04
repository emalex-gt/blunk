<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\User;
use App\Services\ManualBillingOpeningService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OpenManualBillingInventory extends Command
{
    protected $signature = 'manual-billing:open-inventory
        {branch} {product?} {quantity?} {effective-at? : Fecha ISO 8601 con zona horaria}
        {--csv= : Archivo CSV con product_id,quantity} {--cutoff= : Fecha ISO 8601 para todo el CSV}
        {--dry-run : Valida sin registrar aperturas}
        {--actor= : ID del usuario responsable} {--reason= : Fuente y justificación de la apertura}';

    protected $description = 'Registra la apertura auditada de un producto en el inventario de control';

    public function handle(ManualBillingOpeningService $openings): int
    {
        $file = $this->option('csv');
        $single = [$this->argument('product'), $this->argument('quantity'), $this->argument('effective-at')];
        if (($file !== null && array_filter($single, fn ($value) => $value !== null))
            || ($file === null && $this->option('cutoff') !== null)) {
            $this->error('Usa los argumentos de apertura individual o las opciones --csv y --cutoff.');

            return self::FAILURE;
        }

        $validator = Validator::make([
            'branch' => $this->argument('branch'),
            'effective_at' => $file !== null ? $this->option('cutoff') : $this->argument('effective-at'),
            'actor' => $this->option('actor'),
        ], [
            'branch' => ['required', 'integer', 'min:1'],
            'effective_at' => ['required', 'string'],
            'actor' => ['required', 'integer', 'min:1'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $data = $validator->validated();
        $branch = Branch::query()->find($data['branch']);
        $actor = User::query()->find($data['actor']);
        if (! $branch || ! $actor) {
            $this->error('La sucursal o el responsable no existen.');

            return self::FAILURE;
        }

        try {
            $quantities = $file !== null
                ? $this->readCsv($file, $openings)
                : [$openings->validatedRow($single[0], $single[1], 'Apertura individual')];
            $dryRun = (bool) $this->option('dry-run');
            $count = $openings->register($branch, $actor, $quantities, $this->option('reason'), $data['effective_at'], $dryRun);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $errors) {
                foreach ($errors as $error) {
                    $this->error($error);
                }
            }

            return self::FAILURE;
        }

        $this->info($dryRun ? "Simulación sin escrituras. Aperturas nuevas: {$count}." : "Aperturas registradas: {$count}.");

        return self::SUCCESS;
    }

    private function readCsv(string $path, ManualBillingOpeningService $openings): array
    {
        $stream = is_file($path) && is_readable($path) ? @fopen($path, 'rb') : false;
        if ($stream === false) {
            throw ValidationException::withMessages(['csv' => 'No se pudo leer el archivo CSV.']);
        }

        try {
            $header = fgetcsv($stream, escape: '');
            if ($header !== false) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            }
            if ($header !== ['product_id', 'quantity']) {
                throw ValidationException::withMessages(['csv' => 'La cabecera CSV debe ser product_id,quantity.']);
            }

            $records = [];
            $line = 1;
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                $line++;
                if (count($row) !== 2) {
                    throw ValidationException::withMessages(['csv' => "Registro {$line}: se requieren dos columnas."]);
                }
                $records[] = $openings->validatedRow($row[0], $row[1], "Registro {$line}");
            }
            if (! feof($stream) || $records === []) {
                throw ValidationException::withMessages(['csv' => 'El CSV está vacío o no se pudo leer por completo.']);
            }

            return $records;
        } finally {
            fclose($stream);
        }
    }
}
