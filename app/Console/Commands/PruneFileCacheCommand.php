<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Le driver de cache `file` ne supprime une entrée expirée que lorsqu'on la relit : celles qu'on ne
 * relit jamais (corps de messages `imap-body-ids:*`, une par message lu, 6 h) restent sur le disque
 * indéfiniment. Cette commande les efface (T-065).
 */
class PruneFileCacheCommand extends Command
{
    protected $signature = 'cache:prune-files';

    protected $description = 'Supprime les entrées expirées du cache fichier';

    public function handle(): int
    {
        if (config('cache.stores.'.config('cache.default').'.driver') !== 'file') {
            $this->info('Cache par défaut hors driver file : rien à faire.');

            return self::SUCCESS;
        }

        $path = (string) config('cache.stores.'.config('cache.default').'.path');
        $deleted = 0;
        foreach (is_dir($path) ? File::allFiles($path) : [] as $file) {
            // Format du FileStore : les 10 premiers octets sont l'horodatage d'expiration
            $handle = @fopen($file->getPathname(), 'r');
            $expires = $handle ? fread($handle, 10) : false;
            $handle && fclose($handle);
            // Fichier réécrit il y a moins d'une minute (verrou repris entre la lecture et
            // l'effacement) : laissé, il sera relu au prochain passage (revue r20)
            if ($expires !== false && ctype_digit($expires) && (int) $expires < now()->getTimestamp()
                && @filemtime($file->getPathname()) < time() - 60) {
                $deleted += (int) @unlink($file->getPathname());
            }
        }

        $this->info("{$deleted} entrée(s) expirée(s) supprimée(s).");

        return self::SUCCESS;
    }
}
