import { Component, OnInit, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import {
  LoyaltyAdminService,
  LoyaltyCardAdminItem,
  LoyaltyAdminKpis
} from '../../../core/services/loyalty-admin.service';
import { NuvexNotificationService } from '../../../core/services/nuvex-notification.service';

@Component({
  selector: 'app-admin-loyalty',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './admin-loyalty.component.html',
})
export class AdminLoyaltyComponent implements OnInit {
  private loyaltyService = inject(LoyaltyAdminService);
  private nuvexNotify = inject(NuvexNotificationService);

  readonly cards = signal<LoyaltyCardAdminItem[]>([]);
  readonly kpis = signal<LoyaltyAdminKpis>({
    total_cards: 0,
    total_stamps_earned: 0,
    available_rewards_total: 0,
    total_rewards_redeemed: 0,
  });

  readonly loading = signal<boolean>(false);
  readonly searchQuery = signal<string>('');
  readonly onlyWithRewards = signal<boolean>(false);
  readonly currentPage = signal<number>(1);
  readonly lastPage = signal<number>(1);
  readonly totalItems = signal<number>(0);
  readonly perPage = 15;

  // Detail modal state
  readonly detailModalOpen = signal<boolean>(false);
  readonly detailLoading = signal<boolean>(false);
  readonly selectedCard = signal<LoyaltyCardAdminItem | null>(null);
  readonly copiedToken = signal<boolean>(false);

  // Loyalty target setting (parametrizable)
  stampsPerRewardInput = 10;
  readonly currentStampsPerReward = signal<number>(10);
  readonly savingSettings = signal<boolean>(false);

  // Manual adjustment form inside modal
  adjustForm = {
    stamps_delta: 1,
    rewards_delta: 0,
    reason: ''
  };
  readonly savingAdjust = signal<boolean>(false);

  getStampSlots(total: number = 10): number[] {
    const count = Math.max(2, total || 10);
    return Array.from({ length: count }, (_, i) => i + 1);
  }

  ngOnInit(): void {
    this.loadCards(1);
  }

  loadCards(page: number = 1): void {
    this.loading.set(true);
    this.loyaltyService.getCards({
      search: this.searchQuery(),
      has_rewards: this.onlyWithRewards(),
      page,
      per_page: this.perPage,
    }).subscribe({
      next: res => {
        this.cards.set(res.data || []);
        this.kpis.set(res.kpis || {
          total_cards: 0,
          total_stamps_earned: 0,
          available_rewards_total: 0,
          total_rewards_redeemed: 0,
        });
        if (res.settings?.stamps_per_reward) {
          this.currentStampsPerReward.set(res.settings.stamps_per_reward);
          this.stampsPerRewardInput = res.settings.stamps_per_reward;
        }
        this.currentPage.set(res.meta?.current_page || page);
        this.lastPage.set(res.meta?.last_page || 1);
        this.totalItems.set(res.meta?.total || 0);
        this.loading.set(false);
      },
      error: err => {
        this.loading.set(false);
        this.nuvexNotify.error('Error al cargar tarjetas', err?.error?.message || 'No se pudo consultar el listado de fidelización.');
      }
    });
  }

  saveSettings(): void {
    const val = Math.round(Number(this.stampsPerRewardInput || 0));
    if (val < 2 || val > 30) {
      this.nuvexNotify.warning('Valor fuera de rango', 'Ingresa una cantidad entre 2 y 30 sellos para el lavado gratis.');
      return;
    }

    this.savingSettings.set(true);
    this.loyaltyService.updateSettings(val).subscribe({
      next: res => {
        this.savingSettings.set(false);
        const updated = res.data?.stamps_per_reward ?? val;
        this.currentStampsPerReward.set(updated);
        this.stampsPerRewardInput = updated;
        this.nuvexNotify.success('Meta actualizada', res.message || `Ahora se requieren ${updated} sellos para 1 lavado gratis.`);
        this.loadCards(this.currentPage());
      },
      error: err => {
        this.savingSettings.set(false);
        this.nuvexNotify.error('Error al guardar', err?.error?.message || 'No se pudo actualizar la meta de sellos.');
      }
    });
  }

  onSearchChange(value: string): void {
    this.searchQuery.set(value);
    this.loadCards(1);
  }

  toggleRewardsFilter(): void {
    this.onlyWithRewards.update(v => !v);
    this.loadCards(1);
  }

  goToPage(page: number): void {
    if (page < 1 || page > this.lastPage() || page === this.currentPage()) return;
    this.loadCards(page);
  }

  openDetail(card: LoyaltyCardAdminItem): void {
    this.selectedCard.set(card);
    this.detailModalOpen.set(true);
    this.detailLoading.set(true);
    this.copiedToken.set(false);
    this.adjustForm = { stamps_delta: 1, rewards_delta: 0, reason: '' };

    this.loyaltyService.getCardDetail(card.id).subscribe({
      next: res => {
        if (res.data) {
          this.selectedCard.set(res.data);
        }
        this.detailLoading.set(false);
      },
      error: () => {
        this.detailLoading.set(false);
      }
    });
  }

  closeDetail(): void {
    this.detailModalOpen.set(false);
    this.selectedCard.set(null);
  }

  getPublicCardUrl(card: LoyaltyCardAdminItem): string {
    return `${window.location.origin}/mi-tarjeta/${card.card_token}`;
  }

  copyPublicLink(card: LoyaltyCardAdminItem): void {
    const url = this.getPublicCardUrl(card);
    navigator.clipboard.writeText(url).then(() => {
      this.copiedToken.set(true);
      this.nuvexNotify.success('Enlace copiado', 'El enlace personal de la Tarjeta de Sellos fue copiado al portapapeles.');
      setTimeout(() => this.copiedToken.set(false), 2500);
    });
  }

  submitAdjustment(): void {
    const card = this.selectedCard();
    if (!card) return;

    const stampsDelta = Number(this.adjustForm.stamps_delta || 0);
    const rewardsDelta = Number(this.adjustForm.rewards_delta || 0);
    const reason = (this.adjustForm.reason || '').trim();

    if (stampsDelta === 0 && rewardsDelta === 0) {
      this.nuvexNotify.warning('Ajuste vacío', 'Indica una cantidad distinta de cero en sellos o en lavados gratis.');
      return;
    }

    if (reason.length < 3) {
      this.nuvexNotify.warning('Motivo requerido', 'Escribe un motivo breve para dejar registro en el historial.');
      return;
    }

    this.savingAdjust.set(true);
    this.loyaltyService.adjustCard(card.id, {
      stamps_delta: stampsDelta,
      rewards_delta: rewardsDelta,
      reason,
    }).subscribe({
      next: res => {
        this.savingAdjust.set(false);
        if (res.data) {
          this.selectedCard.set(res.data);
        }
        this.adjustForm = { stamps_delta: 1, rewards_delta: 0, reason: '' };
        this.nuvexNotify.success('Tarjeta actualizada', res.message || 'El ajuste manual fue aplicado correctamente.');
        this.loadCards(this.currentPage());
      },
      error: err => {
        this.savingAdjust.set(false);
        this.nuvexNotify.error('Error al ajustar', err?.error?.message || 'No se pudo aplicar el ajuste.');
      }
    });
  }

  formatDate(iso?: string | null): string {
    if (!iso) return '—';
    try {
      const d = new Date(iso);
      return d.toLocaleDateString('es-CO', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
      });
    } catch {
      return '—';
    }
  }

  transactionTypeLabel(type: string): string {
    switch (type) {
      case 'earn': return 'Sello acreditado';
      case 'redeem': return 'Canje lavado gratis';
      case 'refund': return 'Devolución por cancelación';
      case 'manual_adjust': return 'Ajuste manual';
      default: return 'Movimiento';
    }
  }
}
