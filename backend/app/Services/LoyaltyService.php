<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyTransaction;
use App\Models\Service;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LoyaltyService
{
    /**
     * Obtiene la cantidad de sellos configurada para desbloquear 1 lavado gratis en el tenant.
     */
    public function getStampsPerReward(?int $tenantId = null): int
    {
        if (app()->has('active_tenant')) {
            $active = app('active_tenant');
            if ($active instanceof Tenant && (! $tenantId || (int) $active->id === (int) $tenantId)) {
                return $active->getLoyaltyStampsPerReward();
            }
        }

        if ($tenantId) {
            $tenant = Tenant::find($tenantId);
            if ($tenant) {
                return $tenant->getLoyaltyStampsPerReward();
            }
        }

        return LoyaltyCard::STAMPS_PER_REWARD;
    }

    /**
     * Obtiene o crea la tarjeta de sellos para un cliente.
     */
    public function getOrCreateCardForCustomer(Customer $customer): LoyaltyCard
    {
        $card = LoyaltyCard::withoutGlobalScopes()
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id)
            ->first();

        if ($card) {
            return $card;
        }

        return LoyaltyCard::create([
            'tenant_id' => $customer->tenant_id,
            'customer_id' => $customer->id,
            'stamps_count' => 0,
            'total_stamps_earned' => 0,
            'available_rewards' => 0,
            'total_rewards_redeemed' => 0,
        ]);
    }

    /**
     * Busca la tarjeta de sellos de un cliente a partir de su número de celular.
     */
    public function findCardByPhone(string $phone, ?int $tenantId = null): ?LoyaltyCard
    {
        $cleanPhone = preg_replace('/\D/', '', $phone);
        if (strlen($cleanPhone) < 7) {
            return null;
        }

        $lastDigits = substr($cleanPhone, -10);

        $customerQuery = Customer::withoutGlobalScopes()
            ->where('phone', 'LIKE', "%{$lastDigits}");

        if ($tenantId) {
            $customerQuery->where('tenant_id', $tenantId);
        }

        $customer = $customerQuery->first();
        if (!$customer) {
            return null;
        }

        return $this->getOrCreateCardForCustomer($customer);
    }

    /**
     * Calcula cuántos sellos (cascos) otorga una cita según la configuración de sus servicios.
     */
    public function calculateStampsForAppointment(Appointment $appointment): int
    {
        if ($appointment->is_loyalty_reward) {
            return 0;
        }

        $totalStamps = 0;

        if (!empty($appointment->services_payload) && is_array($appointment->services_payload)) {
            $ids = array_values(array_filter(array_column($appointment->services_payload, 'id')));
            if (!empty($ids)) {
                $servicesById = Service::withoutGlobalScopes()
                    ->whereIn('id', $ids)
                    ->get()
                    ->keyBy('id');

                foreach ($appointment->services_payload as $item) {
                    $sid = (int) ($item['id'] ?? 0);
                    $svc = $servicesById->get($sid);
                    $stamps = $svc ? (int) ($svc->loyalty_stamps ?? 1) : 1;
                    $totalStamps += max(0, $stamps);
                }

                return $totalStamps;
            }
        }

        if ($appointment->service_id) {
            $svc = $appointment->service ?: Service::withoutGlobalScopes()->find($appointment->service_id);
            if ($svc) {
                return max(0, (int) ($svc->loyalty_stamps ?? 1));
            }
        }

        return 1;
    }

    /**
     * Acredita sellos automáticamente cuando una cita pasa a estado COMPLETADO.
     * Idempotente: nunca acredita dos veces por la misma cita.
     */
    public function awardStampsForCompletedAppointment(Appointment $appointment): ?LoyaltyTransaction
    {
        if (!Schema::hasTable('loyalty_cards') || !Schema::hasTable('loyalty_transactions')) {
            return null;
        }

        if ($appointment->is_loyalty_reward) {
            return null;
        }

        $stampsToAdd = $this->calculateStampsForAppointment($appointment);
        if ($stampsToAdd <= 0) {
            return null;
        }

        // Asegurar cliente vinculado
        $customer = $appointment->customer;
        if (!$customer && !empty($appointment->client_phone)) {
            $customer = Customer::syncFromAppointment($appointment);
            if ($customer && $appointment->customer_id !== $customer->id) {
                $appointment->updateQuietly(['customer_id' => $customer->id]);
            }
        }

        if (!$customer) {
            return null;
        }

        return DB::transaction(function () use ($appointment, $customer, $stampsToAdd) {
            $alreadyAwarded = LoyaltyTransaction::withoutGlobalScopes()
                ->where('appointment_id', $appointment->id)
                ->where('type', LoyaltyTransaction::TYPE_EARN)
                ->exists();

            if ($alreadyAwarded) {
                return null;
            }

            $card = LoyaltyCard::withoutGlobalScopes()
                ->where('tenant_id', $customer->tenant_id)
                ->where('customer_id', $customer->id)
                ->lockForUpdate()
                ->first();

            if (!$card) {
                $card = LoyaltyCard::create([
                    'tenant_id' => $customer->tenant_id,
                    'customer_id' => $customer->id,
                    'stamps_count' => 0,
                    'total_stamps_earned' => 0,
                    'available_rewards' => 0,
                    'total_rewards_redeemed' => 0,
                ]);
            }

            $stampsPerReward = $this->getStampsPerReward($card->tenant_id);
            $newCycleTotal = (int) $card->stamps_count + $stampsToAdd;
            $rewardsUnlocked = intdiv($newCycleTotal, $stampsPerReward);
            $remainingStamps = $newCycleTotal % $stampsPerReward;

            $card->stamps_count = $remainingStamps;
            $card->total_stamps_earned = (int) $card->total_stamps_earned + $stampsToAdd;
            $card->available_rewards = (int) $card->available_rewards + $rewardsUnlocked;
            $card->last_stamp_at = now();
            $card->save();

            $serviceName = $appointment->services_names ?: ($appointment->service?->name ?? 'Servicio');
            $desc = $rewardsUnlocked > 0
                ? "{$serviceName} (+{$stampsToAdd} " . ($stampsToAdd === 1 ? 'sello' : 'sellos') . " · ¡Desbloqueó {$rewardsUnlocked} lavado gratis!)"
                : "{$serviceName} (+{$stampsToAdd} " . ($stampsToAdd === 1 ? 'sello' : 'sellos') . ')';

            return LoyaltyTransaction::create([
                'tenant_id' => $card->tenant_id,
                'loyalty_card_id' => $card->id,
                'appointment_id' => $appointment->id,
                'type' => LoyaltyTransaction::TYPE_EARN,
                'stamps_delta' => $stampsToAdd,
                'rewards_delta' => $rewardsUnlocked,
                'description' => mb_substr($desc, 0, 250),
            ]);
        });
    }

    /**
     * Descuenta 1 lavado gratis disponible al agendar una cita con canje $0.
     * Debe llamarse dentro de la transacción de creación de cita.
     */
    public function redeemRewardForAppointment(Customer $customer, Appointment $appointment): LoyaltyTransaction
    {
        $card = LoyaltyCard::withoutGlobalScopes()
            ->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id)
            ->lockForUpdate()
            ->first();

        if (!$card || $card->available_rewards < 1) {
            throw new \DomainException('No tienes lavados gratis disponibles en tu tarjeta de sellos.');
        }

        $card->available_rewards = (int) $card->available_rewards - 1;
        $card->total_rewards_redeemed = (int) $card->total_rewards_redeemed + 1;
        $card->save();

        $serviceName = $appointment->services_names ?: ($appointment->service?->name ?? 'Lavado');

        return LoyaltyTransaction::create([
            'tenant_id' => $card->tenant_id,
            'loyalty_card_id' => $card->id,
            'appointment_id' => $appointment->id,
            'type' => LoyaltyTransaction::TYPE_REDEEM,
            'stamps_delta' => 0,
            'rewards_delta' => -1,
            'description' => mb_substr("Canje de Lavado Gratis en cita #{$appointment->appointment_number} ({$serviceName})", 0, 250),
        ]);
    }

    /**
     * Devuelve el premio de lavado gratis si la cita canjeada es cancelada.
     */
    public function refundRewardForCancelledAppointment(Appointment $appointment): ?LoyaltyTransaction
    {
        if (!Schema::hasTable('loyalty_cards') || !Schema::hasTable('loyalty_transactions')) {
            return null;
        }

        if (!$appointment->is_loyalty_reward) {
            return null;
        }

        return DB::transaction(function () use ($appointment) {
            $redeemTx = LoyaltyTransaction::withoutGlobalScopes()
                ->where('appointment_id', $appointment->id)
                ->where('type', LoyaltyTransaction::TYPE_REDEEM)
                ->first();

            if (!$redeemTx) {
                return null;
            }

            $alreadyRefunded = LoyaltyTransaction::withoutGlobalScopes()
                ->where('appointment_id', $appointment->id)
                ->where('type', LoyaltyTransaction::TYPE_REFUND)
                ->exists();

            if ($alreadyRefunded) {
                return null;
            }

            $card = LoyaltyCard::withoutGlobalScopes()
                ->where('id', $redeemTx->loyalty_card_id)
                ->lockForUpdate()
                ->first();

            if (!$card) {
                return null;
            }

            $card->available_rewards = (int) $card->available_rewards + 1;
            $card->total_rewards_redeemed = max(0, (int) $card->total_rewards_redeemed - 1);
            $card->save();

            return LoyaltyTransaction::create([
                'tenant_id' => $card->tenant_id,
                'loyalty_card_id' => $card->id,
                'appointment_id' => $appointment->id,
                'type' => LoyaltyTransaction::TYPE_REFUND,
                'stamps_delta' => 0,
                'rewards_delta' => 1,
                'description' => "Devolución de Lavado Gratis por cancelación de cita #{$appointment->appointment_number}",
            ]);
        });
    }

    /**
     * Ajuste manual de sellos o premios desde el panel administrativo.
     */
    public function adjustCard(
        LoyaltyCard $card,
        int $stampsDelta,
        int $rewardsDelta,
        string $reason
    ): LoyaltyTransaction {
        return DB::transaction(function () use ($card, $stampsDelta, $rewardsDelta, $reason) {
            $locked = LoyaltyCard::withoutGlobalScopes()
                ->where('id', $card->id)
                ->lockForUpdate()
                ->firstOrFail();

            $stampsPerReward = $this->getStampsPerReward($locked->tenant_id);
            $newStamps = (int) $locked->stamps_count + $stampsDelta;
            $extraRewards = 0;

            if ($newStamps >= $stampsPerReward) {
                $extraRewards = intdiv($newStamps, $stampsPerReward);
                $newStamps = $newStamps % $stampsPerReward;
            } elseif ($newStamps < 0) {
                $newStamps = 0;
            }

            $totalRewardsDelta = $rewardsDelta + $extraRewards;
            $locked->stamps_count = $newStamps;
            if ($stampsDelta > 0) {
                $locked->total_stamps_earned = (int) $locked->total_stamps_earned + $stampsDelta;
                $locked->last_stamp_at = now();
            }
            $locked->available_rewards = max(0, (int) $locked->available_rewards + $totalRewardsDelta);
            $locked->save();

            return LoyaltyTransaction::create([
                'tenant_id' => $locked->tenant_id,
                'loyalty_card_id' => $locked->id,
                'appointment_id' => null,
                'type' => LoyaltyTransaction::TYPE_ADJUST,
                'stamps_delta' => $stampsDelta,
                'rewards_delta' => $totalRewardsDelta,
                'description' => mb_substr(trim($reason) ?: 'Ajuste manual administrativo', 0, 250),
            ]);
        });
    }
}
