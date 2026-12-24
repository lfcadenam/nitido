<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantProfileController extends Controller
{
    /**
     * Retorna la identidad de marca comercial del Tenant activo.
     */
    public function show(Request $request): JsonResponse
    {
        $tenant = app()->has('active_tenant') 
            ? app('active_tenant') 
            : Tenant::where('is_active', true)->first();

        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró un salón activo.',
            ], 404);
        }

        $workingDays = $tenant->workingSchedules()
            ->withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_working_day', true)
            ->orderBy('day_of_week')
            ->pluck('day_of_week')
            ->map(fn ($day) => (int) $day)
            ->values()
            ->all();

        if (empty($workingDays)) {
            $workingDays = [1, 2, 3, 4, 5, 6];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $tenant->id,
                'name' => $tenant->display_name ?: $tenant->name,
                'full_name' => $tenant->name,
                'short_name' => $tenant->short_name,
                'display_name' => $tenant->display_name,
                'business_type' => $tenant->business_type ?: 'LAVADO DE CASCOS',
                'slug' => $tenant->slug,
                'domain' => $tenant->domain,
                'city' => $tenant->city ?: 'Bogotá, Colombia',
                'address' => $tenant->address,
                'phone' => $tenant->phone,
                'whatsapp_number' => $tenant->whatsapp_number ?: $tenant->phone,
                'whatsapp_url' => $tenant->whatsapp_url,
                'email' => $tenant->email,
                'specialties' => $tenant->specialties ?: 'Lavado profundo y desinfección a vapor de cascos',
                'schedule_summary' => $tenant->schedule_summary ?: 'Lunes a Sábado 8:00 AM - 6:00 PM',
                'primary_color' => $tenant->primary_color ?: '#0284c7',
                'logo_path' => $tenant->logo_url,
                'logo_url' => $tenant->logo_url,
                'is_bold_enabled' => $tenant->isBoldConfigured(),
                'max_concurrent_slots' => $tenant->getMaxConcurrentSlots(),
                'max_daily_capacity' => $tenant->getMaxDailyCapacity(),
                'require_deposit' => $tenant->requiresDeposit(),
                'working_days' => $workingDays,
            ],
        ]);
    }
}
