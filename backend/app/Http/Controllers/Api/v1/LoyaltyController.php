<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyCard;
use App\Models\Tenant;
use App\Services\LoyaltyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LoyaltyController extends Controller
{
    public function __construct(
        protected LoyaltyService $loyaltyService
    ) {}

    /**
     * Consulta pública de tarjeta de sellos mediante su token único.
     */
    public function showByToken(string $token): JsonResponse
    {
        $cleanToken = trim($token);
        if (strlen($cleanToken) < 8) {
            return response()->json([
                'success' => false,
                'message' => 'Enlace de tarjeta inválido.',
            ], 404);
        }

        $card = LoyaltyCard::withoutGlobalScopes()
            ->with([
                'customer',
                'tenant',
                'transactions' => fn ($q) => $q->latest('id')->limit(20),
            ])
            ->where('card_token', $cleanToken)
            ->first();

        if (! $card) {
            return response()->json([
                'success' => false,
                'message' => 'No encontramos una Tarjeta de Sellos asociada a este enlace.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->formatPublicCard($card),
        ]);
    }

    /**
     * Consulta pública de tarjeta de sellos ingresando el número de celular.
     */
    public function lookupByPhone(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => 'required|string|min:7|max:20',
        ]);

        $tenant = app()->has('active_tenant')
            ? app('active_tenant')
            : Tenant::where('is_active', true)->first();

        $card = $this->loyaltyService->findCardByPhone($validated['phone'], $tenant?->id);

        if (! $card) {
            return response()->json([
                'success' => false,
                'message' => 'Aún no encontramos una Tarjeta de Sellos con este número de celular. Completa tu primer lavado en NÍTIDO para comenzar a acumular sellos.',
            ], 404);
        }

        $card->load([
            'customer',
            'tenant',
            'transactions' => fn ($q) => $q->latest('id')->limit(20),
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->formatPublicCard($card),
        ]);
    }

    protected function formatPublicCard(LoyaltyCard $card): array
    {
        $phone = (string) ($card->customer?->phone ?? '');
        $digits = preg_replace('/\D/', '', $phone);
        $maskedPhone = strlen($digits) >= 4
            ? '•••• ' . substr($digits, -4)
            : '';

        $stampsPerReward = $card->tenant?->getLoyaltyStampsPerReward() ?? LoyaltyCard::STAMPS_PER_REWARD;

        return [
            'card_token' => $card->card_token,
            'customer_name' => $card->customer?->name ?? 'Cliente NÍTIDO',
            'masked_phone' => $maskedPhone,
            'stamps_count' => (int) $card->stamps_count,
            'stamps_per_reward' => $stampsPerReward,
            'stamps_remaining' => max(0, $stampsPerReward - (int) $card->stamps_count),
            'available_rewards' => (int) $card->available_rewards,
            'total_stamps_earned' => (int) $card->total_stamps_earned,
            'total_rewards_redeemed' => (int) $card->total_rewards_redeemed,
            'last_stamp_at' => $card->last_stamp_at?->toIso8601String(),
            'business' => [
                'name' => $card->tenant?->name ?? 'NÍTIDO',
                'logo_url' => $card->tenant?->logo_url,
            ],
            'transactions' => $card->transactions->map(fn ($tx) => [
                'id' => $tx->id,
                'type' => $tx->type,
                'stamps_delta' => (int) $tx->stamps_delta,
                'rewards_delta' => (int) $tx->rewards_delta,
                'description' => $tx->description,
                'created_at' => $tx->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
