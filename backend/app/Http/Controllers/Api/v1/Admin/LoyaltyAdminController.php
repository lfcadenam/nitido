<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoyaltyCard;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LoyaltyAdminController extends Controller
{
    public function __construct(
        protected LoyaltyService $loyaltyService
    ) {}

    /**
     * Listado paginado de tarjetas de sellos con KPIs globales del tenant.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'has_rewards' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        // Asegurar que todos los clientes existentes del tenant tengan su tarjeta digital inicializada (0/10 sellos)
        $customersWithoutCard = Customer::query()
            ->whereDoesntHave('loyaltyCard')
            ->get();

        foreach ($customersWithoutCard as $customer) {
            $this->loyaltyService->getOrCreateCardForCustomer($customer);
        }

        $query = LoyaltyCard::query()->with(['customer']);

        if (! empty($validated['search'])) {
            $term = '%' . trim($validated['search']) . '%';
            $query->whereHas('customer', function ($q) use ($term) {
                $q->where('name', 'LIKE', $term)
                  ->orWhere('phone', 'LIKE', $term)
                  ->orWhere('email', 'LIKE', $term);
            });
        }

        if ($request->boolean('has_rewards')) {
            $query->where('available_rewards', '>', 0);
        }

        $query->orderByDesc('available_rewards')
            ->orderByDesc('stamps_count')
            ->orderByDesc('last_stamp_at')
            ->orderByDesc('id');

        $perPage = (int) ($validated['per_page'] ?? 15);
        $paginated = $query->paginate($perPage);

        // KPIs globales del tenant actual
        $kpisRow = LoyaltyCard::query()
            ->selectRaw('COUNT(*) as total_cards')
            ->selectRaw('COALESCE(SUM(total_stamps_earned), 0) as total_stamps_earned')
            ->selectRaw('COALESCE(SUM(available_rewards), 0) as available_rewards_total')
            ->selectRaw('COALESCE(SUM(total_rewards_redeemed), 0) as total_rewards_redeemed')
            ->first();

        $stampsPerReward = $this->loyaltyService->getStampsPerReward();

        return response()->json([
            'success' => true,
            'data' => collect($paginated->items())->map(fn (LoyaltyCard $card) => $this->formatCardSummary($card, $stampsPerReward)),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
            'kpis' => [
                'total_cards' => (int) ($kpisRow->total_cards ?? 0),
                'total_stamps_earned' => (int) ($kpisRow->total_stamps_earned ?? 0),
                'available_rewards_total' => (int) ($kpisRow->available_rewards_total ?? 0),
                'total_rewards_redeemed' => (int) ($kpisRow->total_rewards_redeemed ?? 0),
            ],
            'settings' => [
                'stamps_per_reward' => $stampsPerReward,
            ],
        ]);
    }

    /**
     * Actualiza la cantidad de sellos requeridos para obtener 1 lavado gratis en el negocio activo.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stamps_per_reward' => 'required|integer|min:2|max:30',
        ]);

        $tenant = app()->has('active_tenant') ? app('active_tenant') : null;
        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo identificar el negocio activo.',
            ], 422);
        }

        $tenant->loyalty_stamps_per_reward = (int) $validated['stamps_per_reward'];
        $tenant->save();

        return response()->json([
            'success' => true,
            'message' => "Meta actualizada: cada {$tenant->loyalty_stamps_per_reward} sellos el cliente obtiene 1 lavado gratis (lavada #" . ($tenant->loyalty_stamps_per_reward + 1) . ').',
            'data' => [
                'stamps_per_reward' => (int) $tenant->loyalty_stamps_per_reward,
            ],
        ]);
    }

    /**
     * Detalle completo de una tarjeta de sellos con su historial de movimientos.
     */
    public function show(int $id): JsonResponse
    {
        $card = LoyaltyCard::query()
            ->with([
                'customer',
                'transactions' => fn ($q) => $q->with('appointment:id,appointment_number,appointment_date')->latest('id')->limit(50),
            ])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $this->formatCardDetail($card),
        ]);
    }

    /**
     * Ajuste manual de sellos o lavados gratis desde el panel administrativo.
     */
    public function adjust(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'stamps_delta' => 'required|integer|min:-10|max:20',
            'rewards_delta' => 'nullable|integer|min:-5|max:5',
            'reason' => 'required|string|min:3|max:200',
        ]);

        $stampsDelta = (int) $validated['stamps_delta'];
        $rewardsDelta = (int) ($validated['rewards_delta'] ?? 0);

        if ($stampsDelta === 0 && $rewardsDelta === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Debes indicar al menos un ajuste en sellos o en lavados gratis.',
            ], 422);
        }

        $card = LoyaltyCard::query()->findOrFail($id);

        $this->loyaltyService->adjustCard(
            $card,
            $stampsDelta,
            $rewardsDelta,
            trim($validated['reason'])
        );

        $card->refresh();
        $card->load([
            'customer',
            'transactions' => fn ($q) => $q->with('appointment:id,appointment_number,appointment_date')->latest('id')->limit(50),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Tarjeta de sellos actualizada correctamente.',
            'data' => $this->formatCardDetail($card),
        ]);
    }

    protected function formatCardSummary(LoyaltyCard $card, ?int $stampsPerReward = null): array
    {
        $baseUrl = '';
        $tenantDomain = trim((string) ($card->tenant?->domain ?? ''));
        if ($tenantDomain !== '' && ! str_contains($tenantDomain, 'localhost')) {
            $baseUrl = str_starts_with($tenantDomain, 'http') ? $tenantDomain : "https://{$tenantDomain}";
        } else {
            $appUrl = trim((string) config('app.url', ''));
            $frontendUrl = trim((string) config('app.frontend_url', ''));
            if ($frontendUrl !== '' && ! str_contains($frontendUrl, 'localhost')) {
                $baseUrl = $frontendUrl;
            } elseif ($appUrl !== '' && ! str_contains($appUrl, 'localhost')) {
                $baseUrl = $appUrl;
            } else {
                $baseUrl = request()->getSchemeAndHttpHost() ?: $appUrl;
            }
        }
        $baseUrl = rtrim($baseUrl, '/');
        $target = $stampsPerReward ?? $this->loyaltyService->getStampsPerReward($card->tenant_id);

        return [
            'id' => $card->id,
            'card_token' => $card->card_token,
            'card_url' => "{$baseUrl}/mi-tarjeta/{$card->card_token}",
            'customer' => [
                'id' => $card->customer?->id,
                'name' => $card->customer?->name ?? 'Cliente',
                'phone' => $card->customer?->phone ?? '',
                'email' => $card->customer?->email,
            ],
            'stamps_count' => (int) $card->stamps_count,
            'stamps_per_reward' => $target,
            'stamps_remaining' => max(0, $target - (int) $card->stamps_count),
            'available_rewards' => (int) $card->available_rewards,
            'total_stamps_earned' => (int) $card->total_stamps_earned,
            'total_rewards_redeemed' => (int) $card->total_rewards_redeemed,
            'last_stamp_at' => $card->last_stamp_at?->toIso8601String(),
        ];
    }

    protected function formatCardDetail(LoyaltyCard $card): array
    {
        $data = $this->formatCardSummary($card);
        $data['transactions'] = $card->transactions->map(fn ($tx) => [
            'id' => $tx->id,
            'type' => $tx->type,
            'stamps_delta' => (int) $tx->stamps_delta,
            'rewards_delta' => (int) $tx->rewards_delta,
            'description' => $tx->description,
            'appointment_number' => $tx->appointment?->appointment_number,
            'appointment_date' => $tx->appointment?->appointment_date?->toDateString(),
            'created_at' => $tx->created_at?->toIso8601String(),
        ])->values();

        return $data;
    }
}
