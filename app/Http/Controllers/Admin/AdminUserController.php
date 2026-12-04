<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminUserController extends Controller
{
    /**
     * Display a listing of admin users.
     */
    public function index()
    {
        $admin = auth('admin')->user();

        if (! $admin || ! $admin->hasPermission('manage_admins')) {
            abort(403, 'Unauthorized');
        }

        $admins = AdminUser::orderBy('role')->orderBy('name')->get();

        return view('admin.users.index', compact('admins'));
    }

    /**
     * Show the form for editing an admin user.
     */
    public function edit(AdminUser $admin)
    {
        $currentAdmin = auth('admin')->user();

        if (! $currentAdmin || ! $currentAdmin->hasPermission('manage_admins')) {
            abort(403, 'Unauthorized');
        }

        return view('admin.users.edit', compact('admin'));
    }

    /**
     * Update the specified admin user.
     */
    public function update(Request $request, AdminUser $admin)
    {
        $currentAdmin = auth('admin')->user();

        if (! $currentAdmin || ! $currentAdmin->hasPermission('manage_admins')) {
            abort(403, 'Unauthorized');
        }

        // Prevent modification of system-defined super admins
        if ($admin->isSystemSuperAdmin()) {
            return back()->with('error', 'Cannot modify system-defined super admin. This user is protected by system configuration.');
        }

        // manage_admins ne suffit pas à toucher un super-admin ni à en créer un (T-025)
        if (self::touchesSuperAdminWithout($currentAdmin, $admin, $request->input('role'))) {
            abort(403, 'Only a super admin can manage super admin accounts.');
        }

        // Ni toucher un compte dont le rôle dépasse ses propres permissions : le rétrograder lui
        // retirerait des droits que l'éditeur n'a pas (revue de e6a6837)
        if ($admin->id !== $currentAdmin->id && ! $currentAdmin->canGrantRole($admin->role)) {
            abort(403, 'You cannot manage an account with permissions you do not have.');
        }

        // Ni rôle plus large que ses propres permissions, pour soi comme pour un autre (T-025)
        if (is_string($request->input('role')) && $request->input('role') !== $admin->role
            && ! $currentAdmin->canGrantRole($request->input('role'))) {
            return back()->with('error', 'You cannot give a role with permissions you do not have.');
        }

        // Prevent self-demotion for super admins
        if ($admin->id === auth('admin')->id() &&
            $admin->role === 'super_admin' &&
            $request->role !== 'super_admin') {
            return back()->with('error', 'You cannot change your own super admin role.');
        }

        // Validate that there's always at least one super admin
        if ($admin->role === 'super_admin' && $request->role !== 'super_admin') {
            $superAdminCount = AdminUser::where('role', 'super_admin')->count();
            if ($superAdminCount <= 1) {
                return back()->with('error', 'There must be at least one super admin.');
            }
        }

        try {
            $validated = $request->validate([
                'role' => 'required|in:super_admin,admin,viewer',
                'permissions' => 'nullable|array',
                'permissions.*' => 'string|in:view_all,manage_tests,manage_email_accounts,manage_providers,manage_admins,delete_data,view_logs,run_commands,system_config',
            ]);
        } catch (ValidationException $e) {
            \Log::error('[AdminUserController] Validation failed', [
                'errors' => $e->errors(),
                'role' => $request->input('role'),
            ]);
            throw $e;
        }

        // Log for debugging
        \Log::info('[AdminUserController] Updating admin user', [
            'target_admin_id' => $admin->id,
            'target_admin_email' => $admin->email,
            'current_role' => $admin->role,
            'new_role' => $validated['role'],
            'updated_by' => $currentAdmin->email,
            'is_active' => $request->has('is_active'),
        ]);

        // On ne donne ni ne retire que les permissions qu'on a soi-même : celles hors de portée de
        // l'éditeur restent telles qu'un super-admin les a posées (T-025).
        $inReach = fn (string $permission) => $currentAdmin->hasPermission($permission);
        $grantable = array_values(array_unique(array_merge(
            array_filter($validated['permissions'] ?? [], $inReach),
            array_filter($admin->permissions ?? [], fn ($p) => ! $inReach($p)),
        )));

        $admin->update([
            'role' => $validated['role'],
            'is_active' => $request->has('is_active'),
            'permissions' => $grantable,
        ]);

        return redirect()->route('admin.users.index')
            ->with('success', 'Admin user updated successfully.');
    }

    /**
     * Toggle admin active status (AJAX)
     */
    public function toggleActive(AdminUser $admin)
    {
        $currentAdmin = auth('admin')->user();

        if (! $currentAdmin || ! $currentAdmin->hasPermission('manage_admins')) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized',
            ], 403);
        }

        if (self::touchesSuperAdminWithout($currentAdmin, $admin)) {
            return response()->json([
                'success' => false,
                'message' => 'Only a super admin can manage super admin accounts.',
            ], 403);
        }

        if ($admin->id !== $currentAdmin->id && ! $currentAdmin->canGrantRole($admin->role)) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot manage an account with permissions you do not have.',
            ], 403);
        }

        // Prevent modification of system-defined super admins
        if ($admin->isSystemSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot modify system-defined super admin.',
            ], 400);
        }

        // Prevent self-deactivation
        if ($admin->id === auth('admin')->id()) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot deactivate your own account.',
            ], 400);
        }

        // Ensure at least one active super admin
        if ($admin->role === 'super_admin' && $admin->is_active) {
            $activeSuperAdmins = AdminUser::where('role', 'super_admin')
                ->where('is_active', true)
                ->count();

            if ($activeSuperAdmins <= 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'There must be at least one active super admin.',
                ], 400);
            }
        }

        $admin->update(['is_active' => ! $admin->is_active]);

        return response()->json([
            'success' => true,
            'is_active' => $admin->is_active,
        ]);
    }

    /**
     * Seul un super-admin touche un compte super-admin ou donne ce rôle (T-025) ; une seule garde
     * pour la modification et l'activation (T-062).
     */
    private static function touchesSuperAdminWithout(AdminUser $current, AdminUser $target, mixed $newRole = null): bool
    {
        return ! $current->isSuperAdmin() && ($target->isSuperAdmin() || $newRole === 'super_admin');
    }
}
