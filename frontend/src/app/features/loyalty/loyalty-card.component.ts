import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { ApiService } from '../../core/services/api.service';
import { PublicLoyaltyCard, SalonProfile } from '../../core/models/booking.models';

@Component({
  selector: 'app-loyalty-card',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterLink],
  templateUrl: './loyalty-card.component.html',
})
export class LoyaltyCardComponent implements OnInit {
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private api = inject(ApiService);

  salon = signal<SalonProfile | null>(null);
  card = signal<PublicLoyaltyCard | null>(null);
  loading = signal<boolean>(false);
  errorMessage = signal<string | null>(null);
  phoneInput = signal<string>('');
  hasTokenRoute = signal<boolean>(false);

  slots = computed<number[]>(() => {
    const total = this.card()?.stamps_per_reward || 10;
    return Array.from({ length: total }, (_, i) => i + 1);
  });

  regularSlots = computed<number[]>(() => {
    const total = this.card()?.stamps_per_reward || 10;
    return Array.from({ length: Math.max(0, total - 1) }, (_, i) => i + 1);
  });

  logoUrl = computed<string>(() => {
    return this.card()?.business?.logo_url
      || this.salon()?.logo_url
      || this.salon()?.logo_path
      || '/assets/brand/logo-nitido-dark.jpg';
  });

  progressPercent = computed<number>(() => {
    const c = this.card();
    if (!c || !c.stamps_per_reward) return 0;
    return Math.min(100, Math.round((c.stamps_count / c.stamps_per_reward) * 100));
  });

  ngOnInit(): void {
    this.api.getSalonProfile().subscribe(profile => this.salon.set(profile));

    this.route.paramMap.subscribe(params => {
      const token = params.get('token');
      if (token && token.trim().length > 0) {
        this.hasTokenRoute.set(true);
        this.loadByToken(token.trim());
      } else {
        this.hasTokenRoute.set(false);
      }
    });
  }

  loadByToken(token: string): void {
    this.loading.set(true);
    this.errorMessage.set(null);

    this.api.getLoyaltyCardByToken(token).subscribe({
      next: res => {
        if (res.success && res.data) {
          this.card.set(res.data);
        } else {
          this.errorMessage.set(res.message || 'No encontramos la tarjeta solicitada.');
          this.card.set(null);
        }
        this.loading.set(false);
      },
      error: err => {
        this.errorMessage.set(err?.error?.message || 'No pudimos consultar tu tarjeta en este momento.');
        this.card.set(null);
        this.loading.set(false);
      }
    });
  }

  lookupByPhone(): void {
    const clean = this.phoneInput().replace(/\D/g, '');
    if (clean.length < 7) {
      this.errorMessage.set('Ingresa un número de celular válido (mínimo 7 dígitos).');
      return;
    }

    this.loading.set(true);
    this.errorMessage.set(null);

    this.api.lookupLoyaltyCardByPhone(clean).subscribe({
      next: res => {
        if (res.success && res.data) {
          this.card.set(res.data);
        } else {
          this.errorMessage.set(res.message || 'Aún no encontramos una tarjeta con este celular.');
          this.card.set(null);
        }
        this.loading.set(false);
      },
      error: err => {
        this.errorMessage.set(err?.error?.message || 'Aún no encontramos una tarjeta con este celular.');
        this.card.set(null);
        this.loading.set(false);
      }
    });
  }

  resetSearch(): void {
    this.card.set(null);
    this.errorMessage.set(null);
    this.phoneInput.set('');
    if (this.hasTokenRoute()) {
      this.router.navigate(['/mi-tarjeta']);
    }
  }

  formatDate(iso?: string | null): string {
    if (!iso) return '';
    try {
      const d = new Date(iso);
      return d.toLocaleDateString('es-CO', {
        day: '2-digit',
        month: 'short',
        year: 'numeric'
      });
    } catch {
      return '';
    }
  }

  transactionTypeLabel(type: string): string {
    switch (type) {
      case 'earn': return 'Sello acreditado';
      case 'redeem': return 'Lavado gratis canjeado';
      case 'refund': return 'Premio devuelto';
      case 'manual_adjust': return 'Ajuste manual';
      default: return 'Movimiento';
    }
  }
}
