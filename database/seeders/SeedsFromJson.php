<?php

namespace Database\Seeders;

use Illuminate\Database\Eloquent\Model;

/**
 * Données de référence lues dans database/seeders/data/*.json, extraites de la production le
 * 2026-12-04 (T-051). Chaque ligne n'est créée que si sa clé est absente : relancer le seed
 * n'écrase jamais une donnée vivante (réglage modifié dans l'admin, règle désactivée).
 */
trait SeedsFromJson
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<int, string>  $key  colonnes qui identifient une ligne
     * @return int lignes créées
     */
    protected function seedFromJson(string $model, string $file, array $key): int
    {
        $rows = json_decode(file_get_contents(__DIR__.'/data/'.$file), true, flags: JSON_THROW_ON_ERROR);
        $created = 0;

        foreach ($rows as $row) {
            $record = $model::firstOrCreate(array_intersect_key($row, array_flip($key)), $row);
            $created += $record->wasRecentlyCreated ? 1 : 0;
        }

        $this->command?->info(sprintf('%s : %d créée(s), %d déjà présente(s)', $file, $created, count($rows) - $created));

        return $created;
    }
}
