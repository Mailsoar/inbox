<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

/**
 * Page « Logs » de l'admin. Le canal est `daily` (config/logging.php, 7 jours) : un fichier par jour,
 * `laravel-AAAA-MM-JJ.log`. La page lisait `laravel.log`, que plus rien n'alimentait (T-012).
 * Seule la fin du fichier est lue (MAX_BYTES) : un journal de plusieurs centaines de Mo ne doit pas
 * être chargé en mémoire à chaque affichage.
 */
class LogsController extends Controller
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    /** Le fichier du jour donné : quotidien d'abord, sinon l'ancien fichier unique. */
    private function fileFor(string $date): ?string
    {
        foreach ([storage_path("logs/laravel-{$date}.log"), storage_path('logs/laravel.log')] as $file) {
            if (File::exists($file)) {
                return $file;
            }
        }

        return null;
    }

    /** @var array<string, array<int, string>> fins de fichier déjà lues pendant la requête */
    private array $tails = [];

    /**
     * Les lignes de la fin du fichier, au plus MAX_BYTES ; la première, coupée, est écartée. Lues une
     * fois par requête : la liste et les statistiques relisaient le même fichier du jour (T-049).
     */
    private function tailLines(string $file): array
    {
        return $this->tails[$file] ??= $this->readTail($file);
    }

    private function readTail(string $file): array
    {
        $size = filesize($file) ?: 0;
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return []; // fichier illisible : page vide plutôt qu'une 500
        }
        if ($size > self::MAX_BYTES) {
            fseek($handle, -self::MAX_BYTES, SEEK_END);
        }
        $content = stream_get_contents($handle);
        fclose($handle);
        $lines = explode("\n", (string) $content);
        if ($size > self::MAX_BYTES) {
            array_shift($lines);
        }

        return $lines;
    }

    public function index(Request $request)
    {
        // Une collection même sans fichier : la vue appelle ->count() (500 quand le fichier manquait)
        $logs = collect();
        $totalLines = 0;
        // Date validée : elle entre dans un nom de fichier
        $date = $request->get('date');
        $date = is_string($date) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) ? $date : now()->format('Y-m-d');
        $filters = [
            'level' => $request->get('level', 'all'),
            'date' => $date,
            'search' => '', // Gardé pour compatibilité de la vue
        ];
        $logFile = $this->fileFor($date);

        if ($logFile) {
            $lines = $this->tailLines($logFile);
            $totalLines = count($lines);

            // Parser les logs
            $logs = [];
            $currentLog = null;
            foreach ($lines as $line) {
                if (preg_match('/^\[([\d-]+\s[\d:]+)\]\s(\w+\.\w+):\s(.+)/', $line, $matches)) {
                    // Nouvelle entrée de log
                    if ($currentLog) {
                        $logs[] = $currentLog;
                    }

                    // Horodatage gardé en chaîne « AAAA-MM-JJ HH:MM:SS » (triable) : seules les entrées
                    // affichées sont converties en dates
                    $currentLog = [
                        'timestamp' => $matches[1],
                        'level' => strtolower(explode('.', $matches[2])[1]),
                        'message' => $matches[3],
                        'stack_trace' => [],
                    ];
                } elseif ($currentLog && trim($line) !== '') {
                    // Stack trace ou continuation du message
                    $currentLog['stack_trace'][] = $line;
                }
            }

            // Ajouter le dernier log
            if ($currentLog) {
                $logs[] = $currentLog;
            }

            // Filtrer les logs
            $logs = collect($logs)->filter(function ($log) use ($filters) {
                // Filtre par niveau
                if ($filters['level'] !== 'all' && $log['level'] !== $filters['level']) {
                    return false;
                }

                // Filtre par date
                if ($filters['date'] && ! str_starts_with($log['timestamp'], $filters['date'])) {
                    return false;
                }

                return true;
            })->sortByDesc('timestamp')->take(100) // Limiter à 100 entrées pour la performance
                ->map(fn ($log) => ['timestamp' => Carbon::parse($log['timestamp'])] + $log);
        }

        // Statistiques des logs
        $logStats = $this->getLogStatistics();

        return view('admin.logs.index', compact('logs', 'filters', 'logStats', 'totalLines'));
    }

    private function getLogStatistics(): array
    {
        $stats = [
            'total' => 0,
            'today' => 0,
            'by_level' => ['error' => 0, 'warning' => 0, 'info' => 0, 'debug' => 0],
            'recent_errors' => [],
        ];

        // Cartes « total », « aujourd'hui » et niveaux : le fichier du jour, comme avant
        $todayFile = $this->fileFor(now()->format('Y-m-d'));
        // Erreurs des dernières 24 h : aussi le fichier quotidien d'hier (sans repli sur laravel.log),
        // pour ne pas repartir de zéro à minuit
        $yesterdayFile = storage_path('logs/laravel-'.now()->subDay()->format('Y-m-d').'.log');

        $today = now()->format('Y-m-d');
        // Comparaison de chaînes « AAAA-MM-JJ HH:MM:SS » : Carbon::parse sur chaque ligne coûtait ~1 s
        $cutoff = now()->subHours(24)->format('Y-m-d H:i:s');
        $pattern = '/^\[([\d-]+\s[\d:]+)\]\s(\w+\.(\w+)):\s(.+)/';

        $sources = array_filter([
            'yesterday' => File::exists($yesterdayFile) ? $yesterdayFile : null,
            'today' => $todayFile,
        ]);

        foreach ($sources as $source => $file) {
            foreach ($this->tailLines($file) as $line) {
                if (! preg_match($pattern, $line, $matches)) {
                    continue;
                }
                $level = strtolower($matches[3]);

                if ($source === 'today') {
                    $stats['total']++;
                    if (isset($stats['by_level'][$level])) {
                        $stats['by_level'][$level]++;
                    }
                    if (str_starts_with($matches[1], $today)) {
                        $stats['today']++;
                    }
                }

                if ($level === 'error' && $matches[1] > $cutoff) {
                    $stats['recent_errors'][] = [
                        'timestamp' => Carbon::parse($matches[1]),
                        'message' => substr($matches[4], 0, 100).'...',
                    ];
                }
            }
        }

        // Limiter les erreurs récentes
        $stats['recent_errors'] = array_slice($stats['recent_errors'], -5);

        return $stats;
    }

    /**
     * Clear all log files
     */
    public function clear()
    {
        try {
            // Tous les fichiers du canal : quotidiens et ancien fichier unique
            foreach (File::glob(storage_path('logs/laravel*.log')) as $logFile) {
                File::put($logFile, '');
            }

            return response()->json([
                'success' => true,
                'message' => 'Logs vidés avec succès',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erreur lors du vidage des logs: '.$e->getMessage(),
            ], 500);
        }
    }
}
