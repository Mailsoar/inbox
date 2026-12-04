<?php

namespace App\Services;

use App\Jobs\ProcessEmailAddressJob;
use App\Models\EmailAccount;
use App\Models\Test;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OptimizedEmailCheckService
{
    protected $console = null;

    /**
     * Process pending email checks with optimized batching
     */
    public function processPendingChecks($console = null)
    {
        $this->console = $console;

        $this->output('========================================');
        $this->output('Starting batch email check process', 'info');

        Log::info('[OptimizedEmailCheck] ========================================');
        Log::info('[OptimizedEmailCheck] Starting batch email check process at '.now()->format('Y-m-d H:i:s'));

        // First, check and mark any tests that have timed out
        $this->checkAndMarkTimeouts();

        // Get active tests that need checking
        $this->output('Getting active tests...');
        $activeTests = $this->getActiveTests();

        // Plus aucune boîte active attendue (une boîte a été désactivée en cours de test) : le test
        // se termine maintenant au lieu d'attendre son expiration (T-045)
        $activeTests = $activeTests->reject(fn ($test) => $test->emailAccounts->every(fn ($account) => $account->pivot->email_received)
            && $test->syncReceivedAndComplete());

        $this->output('Found '.$activeTests->count().' active tests');
        if ($activeTests->isNotEmpty()) {
            $this->output('Test IDs: '.implode(', ', $activeTests->pluck('unique_id')->toArray()));
        }

        Log::info('[OptimizedEmailCheck] Found active tests', [
            'total_tests' => $activeTests->count(),
            'test_ids' => $activeTests->pluck('unique_id')->toArray(),
        ]);

        if ($activeTests->isEmpty()) {
            $this->output('No active tests to process', 'comment');
            Log::info('[OptimizedEmailCheck] No active tests to process');

            return ['dispatched' => 0, 'addresses' => 0, 'errors' => 0];
        }

        // NEW APPROACH: Dispatch ProcessEmailAddressJob for each unique email address
        $this->output('Dispatching address-based jobs...');
        $stats = $this->dispatchAddressJobs($activeTests);

        $this->output("Process completed - Jobs dispatched: {$stats['dispatched']}, Addresses: {$stats['addresses']}", 'info');
        $this->output('========================================');

        Log::info('[OptimizedEmailCheck] Address-based jobs dispatched', $stats);

        return $stats;
    }

    /**
     * Get active tests that need email checking
     */
    protected function getActiveTests()
    {
        // Only get tests that are actively being processed (not timed out)
        return Test::whereIn('status', ['pending', 'in_progress'])
            ->where('timeout_at', '>', now()) // Not yet timed out
            ->with(['emailAccounts' => function ($query) {
                $query->where('is_active', true);
            }])
            ->get();
    }

    /**
     * Output to console if available, otherwise use echo
     */
    protected function output($message, $type = 'line')
    {
        $timestamp = '['.now()->format('H:i:s').'] ';

        if ($this->console) {
            switch ($type) {
                case 'info':
                    $this->console->info($timestamp.$message);
                    break;
                case 'error':
                    $this->console->error($timestamp.$message);
                    break;
                case 'comment':
                    $this->console->comment($timestamp.$message);
                    break;
                case 'warning':
                    $this->console->warn($timestamp.$message);
                    break;
                default:
                    $this->console->line($timestamp.$message);
            }
        } else {
            echo $timestamp.$message."\n";
        }
    }

    /**
     * Check and mark tests that have timed out
     */
    protected function checkAndMarkTimeouts()
    {
        $timedOutTests = Test::whereIn('status', ['pending', 'in_progress'])
            ->where('timeout_at', '<=', now())
            ->get();

        if ($timedOutTests->isNotEmpty()) {
            $this->output('Marking '.$timedOutTests->count().' tests as timeout', 'comment');

            foreach ($timedOutTests as $test) {
                $test->update(['status' => 'timeout']);

                Log::info('[OptimizedEmailCheck] Test marked as timeout', [
                    'test_id' => $test->unique_id,
                    'timeout_at' => $test->timeout_at,
                    'received' => $test->received_emails,
                    'expected' => $test->expected_emails,
                ]);
            }
        }
    }

    /**
     * Dispatch ProcessEmailAddressJob for each unique email address with pending tests
     */
    protected function dispatchAddressJobs($activeTests): array
    {
        // Global lock to prevent concurrent job creation from multiple cron runs
        $globalLock = Cache::lock('global-email-job-dispatch', 30);

        if (! $globalLock->get()) {
            $this->output('  ⚠️ Another process is already dispatching jobs, skipping', 'comment');
            Log::warning('[OptimizedEmailCheck] Could not acquire global lock for job dispatch');

            return ['dispatched' => 0, 'addresses' => 0, 'errors' => 0];
        }

        try {
            // Get unique email addresses that have pending tests
            $emailAccountIds = [];

            foreach ($activeTests as $test) {
                foreach ($test->emailAccounts as $account) {
                    // Only include accounts that haven't received the email yet
                    $pivotData = $account->pivot;
                    if (! $pivotData->email_received) {
                        $emailAccountIds[] = $account->id;
                    }
                }
            }

            $uniqueAccountIds = array_unique($emailAccountIds);
            $emailAccounts = EmailAccount::whereIn('id', $uniqueAccountIds)->get();

            $dispatched = 0;
            $errors = 0;

            foreach ($emailAccounts as $account) {
                try {
                    // Use cache lock to prevent duplicate job dispatch
                    $lockKey = 'job-dispatch:email-address:'.$account->id;
                    $lock = Cache::lock($lockKey, 10); // 10 second lock

                    if ($lock->get()) {
                        try {
                            // Double-check if job exists in queue
                            // Search for the emailAccountId property in the serialized job (PHP serialization format)
                            $existingJob = DB::table('jobs')
                                ->where('queue', 'email-addresses')
                                ->where('payload', 'like', '%emailAccountId";i:'.$account->id.';%')
                                ->first();

                            if (! $existingJob) {
                                // Also check with a more robust method
                                $existingJob = DB::table('jobs')
                                    ->where('queue', 'email-addresses')
                                    ->get()
                                    ->filter(function ($job) use ($account) {
                                        $payload = json_decode($job->payload, true);
                                        if (! isset($payload['data']['command'])) {
                                            return false;
                                        }
                                        try {
                                            $command = unserialize($payload['data']['command']);
                                            $reflection = new \ReflectionClass($command);
                                            if ($reflection->hasProperty('emailAccount')) {
                                                $property = $reflection->getProperty('emailAccount');
                                                $property->setAccessible(true);
                                                $emailAccount = $property->getValue($command);

                                                return $emailAccount->id === $account->id;
                                            }
                                        } catch (\Exception $e) {
                                            return false;
                                        }

                                        return false;
                                    })
                                    ->first();
                            }

                            if (! $existingJob) {
                                ProcessEmailAddressJob::dispatch($account);
                                $dispatched++;

                                $this->output("  ✓ Job dispatched for {$account->email} ({$account->provider})", 'info');

                                Log::info('[OptimizedEmailCheck] Address job dispatched', [
                                    'account' => $account->email,
                                    'provider' => $account->provider,
                                ]);
                            } else {
                                $this->output("  ⏳ Job already queued for {$account->email}", 'comment');

                                Log::debug('[OptimizedEmailCheck] Job already queued for address', [
                                    'account' => $account->email,
                                    'job_id' => $existingJob->id,
                                ]);
                            }
                        } finally {
                            $lock->release();
                        }
                    } else {
                        $this->output("  ⏳ Could not acquire lock for {$account->email}, skipping", 'comment');
                        Log::debug('[OptimizedEmailCheck] Could not acquire lock for address', [
                            'account' => $account->email,
                        ]);
                    }

                } catch (\Exception $e) {
                    $errors++;
                    $this->output("  ✗ Error dispatching job for {$account->email}: ".$e->getMessage(), 'error');

                    Log::error('[OptimizedEmailCheck] Error dispatching address job', [
                        'account' => $account->email,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return [
                'dispatched' => $dispatched,
                'addresses' => $emailAccounts->count(),
                'errors' => $errors,
            ];
        } finally {
            $globalLock->release();
        }
    }
}
