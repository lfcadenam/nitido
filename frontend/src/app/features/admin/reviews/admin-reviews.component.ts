import { Component, OnInit, inject, signal } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import {
  ReviewAdminService,
  AdminReviewItem,
  AdminReviewStats,
} from '../../../core/services/review-admin.service';
import { NuvexNotificationService } from '../../../core/services/nuvex-notification.service';

@Component({
  selector: 'app-admin-reviews',
  standalone: true,
  imports: [CommonModule, FormsModule],
  templateUrl: './admin-reviews.component.html',
})
export class AdminReviewsComponent implements OnInit {
  private reviewAdminService = inject(ReviewAdminService);
  private notifier = inject(NuvexNotificationService);

  readonly loading = signal<boolean>(true);
  readonly reviews = signal<AdminReviewItem[]>([]);
  readonly stats = signal<AdminReviewStats>({
    total: 0,
    average_rating: 0,
    five_star_count: 0,
    public_count: 0,
    featured_count: 0,
    distribution: { 5: 0, 4: 0, 3: 0, 2: 0, 1: 0 },
  });

  readonly currentPage = signal<number>(1);
  readonly lastPage = signal<number>(1);
  readonly totalItems = signal<number>(0);

  readonly filterRating = signal<number | null>(null);
  readonly filterVisibility = signal<'all' | 'public' | 'hidden' | 'featured'>('all');
  readonly searchTerm = signal<string>('');
  readonly busyId = signal<number | null>(null);
  readonly copiedId = signal<number | null>(null);
  readonly selectedReview = signal<AdminReviewItem | null>(null);

  readonly stars = [1, 2, 3, 4, 5];

  ngOnInit(): void {
    this.loadReviews(1);
  }

  openDetail(review: AdminReviewItem): void {
    this.selectedReview.set(review);
  }

  closeDetail(): void {
    this.selectedReview.set(null);
  }

  loadReviews(page: number = 1): void {
    this.loading.set(true);
    this.currentPage.set(page);

    const visibility = this.filterVisibility();
    const isPublic = visibility === 'public' ? true : visibility === 'hidden' ? false : null;
    const isFeatured = visibility === 'featured' ? true : null;

    this.reviewAdminService.getReviews({
      rating: this.filterRating(),
      is_public: isPublic,
      is_featured: isFeatured,
      search: this.searchTerm(),
      page,
      per_page: 12,
    }).subscribe({
      next: (res) => {
        this.loading.set(false);
        this.reviews.set(res?.data || []);
        if (res?.stats) {
          this.stats.set(res.stats);
        }
        this.currentPage.set(res?.meta?.current_page ?? 1);
        this.lastPage.set(res?.meta?.last_page ?? 1);
        this.totalItems.set(res?.meta?.total ?? 0);
      },
      error: () => {
        this.loading.set(false);
        this.notifier.error('No se pudieron cargar las reseñas.');
      }
    });
  }

  onFilterChange(): void {
    this.loadReviews(1);
  }

  clearFilters(): void {
    this.filterRating.set(null);
    this.filterVisibility.set('all');
    this.searchTerm.set('');
    this.loadReviews(1);
  }

  togglePublic(review: AdminReviewItem): void {
    if (this.busyId() === review.id) return;
    this.busyId.set(review.id);

    const nextState = !review.is_public;
    this.reviewAdminService.updateReview(review.id, { is_public: nextState }).subscribe({
      next: (res) => {
        this.busyId.set(null);
        if (res?.success && res.data) {
          this.reviews.update(list => list.map(item => item.id === review.id ? res.data : item));
          if (this.selectedReview()?.id === review.id) {
            this.selectedReview.set(res.data);
          }
          this.notifier.success(nextState ? 'Reseña visible en el portal público.' : 'Reseña ocultada del portal público.');
          this.loadReviews(this.currentPage());
        }
      },
      error: () => {
        this.busyId.set(null);
        this.notifier.error('No se pudo actualizar la visibilidad de la reseña.');
      }
    });
  }

  toggleFeatured(review: AdminReviewItem): void {
    if (this.busyId() === review.id) return;
    this.busyId.set(review.id);

    const nextState = !review.is_featured;
    this.reviewAdminService.updateReview(review.id, { is_featured: nextState }).subscribe({
      next: (res) => {
        this.busyId.set(null);
        if (res?.success && res.data) {
          this.reviews.update(list => list.map(item => item.id === review.id ? res.data : item));
          if (this.selectedReview()?.id === review.id) {
            this.selectedReview.set(res.data);
          }
          this.notifier.success(nextState ? 'Reseña destacada para promoción.' : 'Reseña removida de destacadas.');
          this.loadReviews(this.currentPage());
        }
      },
      error: () => {
        this.busyId.set(null);
        this.notifier.error('No se pudo actualizar el estado destacado.');
      }
    });
  }

  copyTestimonial(review: AdminReviewItem): void {
    const starsText = '★'.repeat(review.rating) + '☆'.repeat(5 - review.rating);
    const body = review.comment
      ? `"${review.comment}"`
      : 'Excelente servicio y atención.';
    const formatted = `${starsText} (${review.rating}/5)\n${body}\n— ${review.client_name} · ${review.service_name}`;

    if (navigator?.clipboard?.writeText) {
      navigator.clipboard.writeText(formatted).then(() => {
        this.copiedId.set(review.id);
        this.notifier.success('Testimonio copiado, listo para compartir en redes.');
        setTimeout(() => {
          if (this.copiedId() === review.id) this.copiedId.set(null);
        }, 2000);
      }).catch(() => {
        this.notifier.error('No se pudo copiar al portapapeles.');
      });
    }
  }

  deleteReview(review: AdminReviewItem): void {
    if (this.busyId() === review.id) return;
    const confirmed = window.confirm(`¿Eliminar definitivamente la reseña de ${review.client_name}?`);
    if (!confirmed) return;

    this.busyId.set(review.id);
    this.reviewAdminService.deleteReview(review.id).subscribe({
      next: () => {
        this.busyId.set(null);
        if (this.selectedReview()?.id === review.id) {
          this.selectedReview.set(null);
        }
        this.notifier.success('Reseña eliminada.');
        this.loadReviews(this.currentPage());
      },
      error: () => {
        this.busyId.set(null);
        this.notifier.error('No se pudo eliminar la reseña.');
      }
    });
  }
}
