<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceController extends Controller
{
    /**
     * List all active beauty services grouped by category.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Service::query()
            ->where('is_active', true)
            ->withCount(['reviews as reviews_count' => fn ($q) => $q->where('is_public', true)])
            ->withAvg(['reviews as average_rating' => fn ($q) => $q->where('is_public', true)], 'rating')
            ->orderBy('is_favorite', 'desc')
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($request->has('category')) {
            $query->where('category', $request->input('category'));
        }

        $services = $query->get()->map(function (Service $service) {
            $service->reviews_count = (int) ($service->reviews_count ?? 0);
            $service->average_rating = $service->reviews_count > 0
                ? round((float) $service->average_rating, 1)
                : 0.0;
            return $service;
        });

        return response()->json([
            'success' => true,
            'data' => $services,
            'meta' => [
                'total' => $services->count(),
                'categories' => Service::query()->where('is_active', true)->pluck('category')->unique()->values(),
            ],
        ]);
    }

    /**
     * Show detailed information of a single service.
     */
    public function show(int $id): JsonResponse
    {
        $service = Service::query()
            ->where('is_active', true)
            ->withCount(['reviews as reviews_count' => fn ($q) => $q->where('is_public', true)])
            ->withAvg(['reviews as average_rating' => fn ($q) => $q->where('is_public', true)], 'rating')
            ->find($id);

        if (! $service) {
            return response()->json([
                'success' => false,
                'message' => 'Servicio no encontrado o inactivo.',
            ], 404);
        }

        $service->reviews_count = (int) ($service->reviews_count ?? 0);
        $service->average_rating = $service->reviews_count > 0
            ? round((float) $service->average_rating, 1)
            : 0.0;

        return response()->json([
            'success' => true,
            'data' => $service,
        ]);
    }
}