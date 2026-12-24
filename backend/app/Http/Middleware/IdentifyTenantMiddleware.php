<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IdentifyTenantMiddleware
{
    /**
     * Resuelve e identifica dinámicamente el Tenant (Salón) activo a partir del dominio HTTP,
     * subdominio, cabecera personalizada o el salón principal activo de la plataforma.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $hasExplicitTenantHint = $request->hasHeader('X-Tenant-Id')
            || $request->query('tenant_id')
            || $request->hasHeader('X-Tenant-Slug')
            || $request->query('tenant')
            || $request->query('slug');

        $alreadyResolvedForThisRequest = (bool) $request->attributes->get('tenant_resolved', false);

        // Si el middleware global se ejecutó antes de auth:sanctum en ESTA misma petición
        // y no hubo encabezado explícito, sincronizar con el tenant asignado al usuario autenticado.
        if (
            $alreadyResolvedForThisRequest
            && ! $hasExplicitTenantHint
            && $request->user()
            && $request->user()->tenant_id
            && (int) (app()->has('active_tenant_id') ? app('active_tenant_id') : 0) !== (int) $request->user()->tenant_id
        ) {
            $userTenant = Tenant::where('is_active', true)->find($request->user()->tenant_id);
            if ($userTenant) {
                app()->instance('active_tenant', $userTenant);
                app()->instance('active_tenant_id', $userTenant->id);

                if (function_exists('view')) {
                    view()->share('activeTenant', $userTenant);
                }
            }
        }

        if (! $alreadyResolvedForThisRequest) {
            app()->forgetInstance('active_tenant');
            app()->forgetInstance('active_tenant_id');

            $host = $request->getHost();
            $cleanHost = preg_replace('/^www\./i', '', strtolower($host));
            $tenant = null;

            // 1. Búsqueda explícita por ID (Cabecera X-Tenant-Id o parámetro tenant_id)
            if ($request->hasHeader('X-Tenant-Id') || $request->query('tenant_id')) {
                $tenantId = $request->header('X-Tenant-Id') ?: $request->query('tenant_id');
                $tenant = Tenant::where('is_active', true)->find($tenantId);
            }

            // 2. Búsqueda explícita por Slug (Cabecera X-Tenant-Slug o parámetros tenant / slug)
            if (! $tenant && ($request->hasHeader('X-Tenant-Slug') || $request->query('tenant') || $request->query('slug'))) {
                $slug = $request->header('X-Tenant-Slug') ?: ($request->query('tenant') ?: $request->query('slug'));
                $tenant = Tenant::where('is_active', true)->where('slug', $slug)->first();
            }

            // 2b. Búsqueda por el usuario autenticado si tiene tenant asignado
            if (! $tenant && $request->user() && $request->user()->tenant_id) {
                $tenant = Tenant::where('is_active', true)->find($request->user()->tenant_id);
            }

            // 3. Búsqueda por coincidencia de dominio asignado
            if (! $tenant) {
                $tenant = Tenant::where('is_active', true)
                    ->where(function ($query) use ($host, $cleanHost) {
                        $query->where('domain', $host)
                            ->orWhere('domain', $cleanHost)
                            ->orWhere('domain', 'http://' . $cleanHost)
                            ->orWhere('domain', 'https://' . $cleanHost)
                            ->orWhere('domain', 'LIKE', '%' . $cleanHost . '%');
                    })
                    ->first();
            }

            // 4. Si aún no se encuentra, verificar si el host contiene el slug de algún tenant activo
            if (! $tenant) {
                $activeTenants = Tenant::where('is_active', true)->get();
                foreach ($activeTenants as $candidate) {
                    if ($candidate->slug && str_contains($cleanHost, (string) $candidate->slug)) {
                        $tenant = $candidate;
                        break;
                    }
                }
            }

            // 5. Fallback inteligente: Salón activo más reciente o principal
            if (! $tenant) {
                $tenant = Tenant::where('is_active', true)->latest('id')->first()
                    ?: Tenant::where('is_active', true)->first();
            }

            // Inyección en el contenedor de dependencias de Laravel para esta petición
            if ($tenant) {
                app()->instance('active_tenant', $tenant);
                app()->instance('active_tenant_id', $tenant->id);

                if (function_exists('view')) {
                    view()->share('activeTenant', $tenant);
                }
            }

            $request->attributes->set('tenant_resolved', true);
        }

        return $next($request);
    }
}
