<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewAdminController extends Controller
{
    /**
     * Listado administrativo de reseñas con métricas resumen y filtros.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'rating' => 'nullable|integer|min:1|max:5',
            'is_public' => 'nullable|boolean',
            'is_featured' => 'nullable|boolean',
            'service_id' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:120',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        // Métricas globales del tenant (sin filtros de búsqueda)
        $statsBase = Review::query();
        $totalCount = (clone $statsBase)->count();
        $averageRating = $totalCount > 0
            ? round((float) (clone $statsBase)->avg('rating'), 1)
            : 0.0;
        $fiveStarCount = (clone $statsBase)->where('rating', 5)->count();
        $publicCount = (clone $statsBase)->where('is_public', true)->count();
        $featuredCount = (clone $statsBase)->where('is_featured', true)->count();

        $distribution = [];
        for ($star = 5; $star >= 1; $star--) {
            $distribution[$star] = (clone $statsBase)->where('rating', $star)->count();
        }

        // Consulta filtrada
        $query = Review::query()
            ->with([
                'appointment:id,appointment_number,appointment_date,client_phone',
                'service:id,name',
            ]);

        if (!empty($validated['rating'])) {
            $query->where('rating', (int) $validated['rating']);
        }

        if ($request->has('is_public') && $request->input('is_public') !== '' && $request->input('is_public') !== null) {
            $query->where('is_public', $request->boolean('is_public'));
        }

        if ($request->has('is_featured') && $request->input('is_featured') !== '' && $request->input('is_featured') !== null) {
            $query->where('is_featured', $request->boolean('is_featured'));
        }

        if (!empty($validated['service_id'])) {
            $query->where('service_id', (int) $validated['service_id']);
        }

        if (!empty($validated['search'])) {
            $term = '%' . trim($validated['search']) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('client_name', 'LIKE', $term)
                  ->orWhere('comment', 'LIKE', $term)
                  ->orWhere('service_name', 'LIKE', $term)
                  ->orWhereHas('appointment', fn ($aq) => $aq->where('appointment_number', 'LIKE', $term));
            });
        }

        $perPage = (int) ($validated['per_page'] ?? 15);
        $paginated = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($paginated->items())->map(fn (Review $r) => $this->formatReview($r)),
            'stats' => [
                'total' => $totalCount,
                'average_rating' => $averageRating,
                'five_star_count' => $fiveStarCount,
                'public_count' => $publicCount,
                'featured_count' => $featuredCount,
                'distribution' => $distribution,
            ],
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * Actualizar visibilidad pública o estado destacado de una reseña.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $review = Review::query()->findOrFail($id);

        $validated = $request->validate([
            'is_public' => 'sometimes|boolean',
            'is_featured' => 'sometimes|boolean',
        ]);

        if (array_key_exists('is_public', $validated)) {
            $review->is_public = (bool) $validated['is_public'];
            if (!$review->is_public) {
                $review->is_featured = false;
            }
        }

        if (array_key_exists('is_featured', $validated)) {
            $review->is_featured = (bool) $validated['is_featured'];
            if ($review->is_featured) {
                $review->is_public = true;
            }
        }

        $review->save();
        $review->load(['appointment:id,appointment_number,appointment_date,client_phone', 'service:id,name']);

        return response()->json([
            'success' => true,
            'message' => 'Reseña actualizada correctamente.',
            'data' => $this->formatReview($review),
        ]);
    }

    /**
     * Eliminar una reseña desde el panel administrativo.
     */
    public function destroy(int $id): JsonResponse
    {
        $review = Review::query()->findOrFail($id);
        $review->delete();

        return response()->json([
            'success' => true,
            'message' => 'Reseña eliminada correctamente.',
        ]);
    }

    protected function formatReview(Review $review): array
    {
        return [
            'id' => $review->id,
            'appointment_id' => $review->appointment_id,
            'appointment_number' => $review->appointment?->appointment_number,
            'appointment_date' => $review->appointment?->appointment_date?->toDateString(),
            'client_name' => $review->client_name,
            'client_phone' => $review->appointment?->client_phone,
            'service_id' => $review->service_id,
            'service_name' => $review->service_name ?: ($review->service?->name ?? 'Servicio'),
            'rating' => (int) $review->rating,
            'comment' => $review->comment,
            'is_public' => (bool) $review->is_public,
            'is_featured' => (bool) $review->is_featured,
            'created_at' => $review->created_at?->toIso8601String(),
            'date_formatted' => $review->created_at?->locale('es')->translatedFormat('d M, Y'),
        ];
    }
}
