import { Component, OnInit, inject, signal, computed } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterModule } from '@angular/router';
import { ApiService } from '../../core/services/api.service';
import { AppointmentReviewContext } from '../../core/models/booking.models';

@Component({
  selector: 'app-review-form',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterModule],
  templateUrl: './review-form.component.html',
})
export class ReviewFormComponent implements OnInit {
  private route = inject(ActivatedRoute);
  private apiService = inject(ApiService);

  readonly loading = signal<boolean>(true);
  readonly submitting = signal<boolean>(false);
  readonly submitted = signal<boolean>(false);
  readonly errorMessage = signal<string | null>(null);
  readonly submitError = signal<string | null>(null);

  readonly context = signal<AppointmentReviewContext | null>(null);
  readonly appointmentNumber = signal<string>('');
  readonly token = signal<string>('');

  readonly rating = signal<number>(0);
  readonly hoveredRating = signal<number>(0);
  readonly comment = signal<string>('');
  readonly displayName = signal<string>('');

  readonly stars = [1, 2, 3, 4, 5];

  readonly activeRating = computed(() => this.hoveredRating() || this.rating());

  readonly ratingLabel = computed(() => {
    switch (this.activeRating()) {
      case 1: return 'Muy malo';
      case 2: return 'Regular';
      case 3: return 'Bueno';
      case 4: return 'Muy bueno';
      case 5: return 'Excelente';
      default: return 'Selecciona una calificación';
    }
  });

  ngOnInit(): void {
    const apptNum = (this.route.snapshot.paramMap.get('appointmentNumber') || '').trim();
    const token = (this.route.snapshot.queryParamMap.get('token') || '').trim();

    this.appointmentNumber.set(apptNum);
    this.token.set(token);

    if (!apptNum || !token) {
      this.loading.set(false);
      this.errorMessage.set('El enlace de calificación está incompleto o no es válido.');
      return;
    }

    this.apiService.getAppointmentReviewContext(apptNum, token).subscribe({
      next: (res) => {
        this.loading.set(false);
        if (res?.success && res.data) {
          this.context.set(res.data);
          this.displayName.set(res.data.client_name || res.data.client_short_name || '');
        } else {
          this.errorMessage.set(res?.message || 'No pudimos cargar la información de tu servicio.');
        }
      },
      error: (err) => {
        this.loading.set(false);
        this.errorMessage.set(err?.error?.message || 'El enlace de calificación no es válido o ha expirado.');
      }
    });
  }

  selectRating(value: number): void {
    this.rating.set(value);
    this.submitError.set(null);
  }

  setHoveredRating(value: number): void {
    this.hoveredRating.set(value);
  }

  submitReview(): void {
    if (this.submitting()) return;

    if (this.rating() < 1 || this.rating() > 5) {
      this.submitError.set('Por favor selecciona de 1 a 5 estrellas antes de enviar.');
      return;
    }

    this.submitting.set(true);
    this.submitError.set(null);

    this.apiService.submitAppointmentReview(this.appointmentNumber(), {
      token: this.token(),
      rating: this.rating(),
      comment: this.comment().trim() || undefined,
      client_name: this.displayName().trim() || undefined,
    }).subscribe({
      next: (res) => {
        this.submitting.set(false);
        if (res?.success) {
          this.submitted.set(true);
          const ctx = this.context();
          if (ctx) {
            this.context.set({
              ...ctx,
              can_review: false,
              already_reviewed: true,
              review: {
                rating: this.rating(),
                comment: this.comment().trim() || null,
                client_name: this.displayName().trim() || ctx.client_name,
                date_formatted: res.data?.date_formatted || 'Hoy',
              },
            });
          }
        } else {
          this.submitError.set(res?.message || 'No se pudo guardar tu calificación.');
        }
      },
      error: (err) => {
        this.submitting.set(false);
        this.submitError.set(err?.error?.message || 'Ocurrió un error al enviar tu calificación. Intenta nuevamente.');
      }
    });
  }
}
