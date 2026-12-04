<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Super-admins système lus dans la configuration : avec la config en cache, la variable
        // d'environnement n'est plus lisible directement (T-052)
        $superAdminEmails = array_values(array_filter(array_map('trim',
            explode(',', (string) config('services.google.allowed_emails', '')))));

        // Update these users to super_admin role if they exist
        if (! empty($superAdminEmails)) {
            $updated = DB::table('admin_users')
                ->whereIn('email', $superAdminEmails)
                ->update([
                    'role' => 'super_admin',
                    'updated_at' => now(),
                ]);

            // Le nombre, pas les adresses
            Log::info('System super admins updated', ['count' => $updated]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Nothing to do - we don't want to remove super admin roles
    }
};
