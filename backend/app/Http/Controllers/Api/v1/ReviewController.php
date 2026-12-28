<?php

namespace App\Http\Controllers\Api\v1;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    /**
     * Listado público de calificaciones y testimonios visibles para promoción en el portal.
     */
    public function publicIndex(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'service_id' => 'nullable|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:50',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $tenant = app()->has('active_tenant')
            ? app('active_tenant')
            : Tenant::where('is_active', true)->first();

        $baseQuery = Review::withoutGlobalScopes()
            ->where('is_public', true);

        if ($tenant) {
            $baseQuery->where('tenant_id', $tenant->id);
        }

        if (!empty($validated['service_id'])) {
            $baseQuery->where('service_id', (int) $validated['service_id']);
        }

        $totalReviews = (clone $baseQuery)->count();
        $averageRating = $totalReviews > 0
            ? round((float) (clone $baseQuery)->avg('rating'), 1)
            : 0.0;

        $orderedQuery = (clone $baseQuery)
            ->with(['service:id,name'])
            ->orderByDesc('is_featured')
            ->orderByDesc('rating')
            ->orderByDesc('created_at');

        $formatReview = function (Review $review): array {
            return [
                'id' => $review->id,
                'client_name' => $review->client_name,
                'service_id' => $review->service_id,
                'service_name' => $review->service_name ?: ($review->service?->name ?? 'Servicio'),
                'rating' => (int) $review->rating,
                'comment' => $review->comment,
                'is_featured' => (bool) $review->is_featured,
                'created_at' => $review->created_at?->toIso8601String(),
                'date_formatted' => $review->created_at?->locale('es')->translatedFormat('d M, Y'),
            ];
        };

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = (int) ($validated['per_page'] ?? 5);
            $paginated = $orderedQuery->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => [
                    'summary' => [
                        'average_rating' => $averageRating,
                        'total_reviews' => $totalReviews,
                    ],
                    'reviews' => collect($paginated->items())->map($formatReview)->values(),
                    'meta' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                    ],
                ],
            ]);
        }

        $limit = (int) ($validated['limit'] ?? 12);
        $reviews = $orderedQuery->limit($limit)->get()->map($formatReview)->values();

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => [
                    'average_rating' => $averageRating,
                    'total_reviews' => $totalReviews,
                ],
                'reviews' => $reviews,
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $limit,
                    'total' => $totalReviews,
                ],
            ],
        ]);
    }

    /**
     * Consulta la información de la cita para renderizar el formulario público de calificación.
     */
    public function showForAppointment(Request $request, string $appointmentNumber): JsonResponse
    {
        $token = trim((string) $request->query('token', ''));

        $appointment = Appointment::withoutGlobalScopes()
            ->with(['tenant', 'service:id,name', 'review'])
            ->where('appointment_number', trim($appointmentNumber))
            ->first();

        if (!$appointment) {
            return response()->json([
                'success' => false,
                'code' => 'NOT_FOUND',
                'message' => 'No encontramos una reserva con ese código.',
            ], 404);
        }

        if (!$appointment->validateSecurityToken($token)) {
            return response()->json([
                'success' => false,
                'code' => 'INVALID_TOKEN',
                'message' => 'El enlace de calificación no es válido o ha expirado.',
            ], 403);
        }

        $tenant = $appointment->tenant;
        $existingReview = $appointment->review;
        $isCompleted = $appointment->status === AppointmentStatus::COMPLETED;

        return response()->json([
            'success' => true,
            'data' => [
                'appointment_number' => $appointment->appointment_number,
                'client_name' => $appointment->client_name,
                'client_short_name' => $appointment->getNotificationClientName(),
                'service_name' => $appointment->services_names ?: ($appointment->service?->name ?? 'Servicio'),
                'date_formatted' => $appointment->appointment_date
                    ? $appointment->appointment_date->locale('es')->translatedFormat('d M, Y')
                    : null,
                'status' => $appointment->status?->value,
                'can_review' => $isCompleted && !$existingReview,
                'already_reviewed' => (bool) $existingReview,
                'review' => $existingReview ? [
                    'rating' => (int) $existingReview->rating,
                    'comment' => $existingReview->comment,
                    'client_name' => $existingReview->client_name,
                    'created_at' => $existingReview->created_at?->toIso8601String(),
                    'date_formatted' => $existingReview->created_at?->locale('es')->translatedFormat('d M, Y'),
                ] : null,
                'business' => [
                    'name' => $tenant?->name ?: config('app.name', 'NÍTIDO'),
                    'business_type' => $tenant?->business_type ?: 'Lavado y Desinfección de Cascos',
                    'logo_url' => $tenant?->logo_path
                        ? (str_starts_with($tenant->logo_path, 'http') || str_starts_with($tenant->logo_path, '/')
                            ? $tenant->logo_path
                            : asset('storage/' . ltrim($tenant->logo_path, '/')))
                        : null,
                ],
            ],
        ]);
    }

    /**
     * Registra la calificación y comentario del cliente para una cita completada.
     */
    public function storeForAppointment(Request $request, string $appointmentNumber): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string|max:64',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
            'client_name' => 'nullable|string|max:120',
        ]);

        $appointment = Appointment::withoutGlobalScopes()
            ->with(['tenant', 'service:id,name', 'review'])
            ->where('appointment_number', trim($appointmentNumber))
            ->first();

        if (!$appointment) {
            return response()->json([
                'success' => false,
                'message' => 'No encontramos la reserva solicitada.',
            ], 404);
        }

        if (!$appointment->validateSecurityToken($validated['token'])) {
            return response()->json([
                'success' => false,
                'message' => 'El enlace de calificación no es válido.',
            ], 403);
        }

        if ($appointment->status !== AppointmentStatus::COMPLETED) {
            return response()->json([
                'success' => false,
                'message' => 'Solo es posible calificar servicios cuyo estado sea Completado.',
            ], 422);
        }

        if ($appointment->review) {
            return response()->json([
                'success' => false,
                'code' => 'ALREADY_REVIEWED',
                'message' => 'Ya registraste tu calificación para este servicio. ¡Muchas gracias!',
            ], 409);
        }

        $displayName = trim((string) ($validated['client_name'] ?? ''));
        if ($displayName === '') {
            $displayName = $appointment->client_name ?: 'Cliente Verificado';
        }

        $comment = isset($validated['comment']) ? trim((string) $validated['comment']) : null;
        if ($comment === '') {
            $comment = null;
        }

        $review = Review::create([
            'tenant_id' => $appointment->tenant_id,
            'appointment_id' => $appointment->id,
            'service_id' => $appointment->service_id,
            'customer_id' => $appointment->customer_id,
            'client_name' => $displayName,
            'service_name' => $appointment->services_names ?: ($appointment->service?->name ?? 'Servicio'),
            'rating' => (int) $validated['rating'],
            'comment' => $comment,
            'is_public' => true,
            'is_featured' => false,
        ]);

        return response()->json([
            'success' => true,
            'message' => '¡Gracias por tu calificación y comentario!',
            'data' => [
                'id' => $review->id,
                'rating' => (int) $review->rating,
                'comment' => $review->comment,
                'client_name' => $review->client_name,
                'service_name' => $review->service_name,
                'created_at' => $review->created_at?->toIso8601String(),
                'date_formatted' => $review->created_at?->locale('es')->translatedFormat('d M, Y'),
            ],
        ], 201);
    }
}
