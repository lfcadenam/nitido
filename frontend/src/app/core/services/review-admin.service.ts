import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../../environments/environment';

export interface AdminReviewItem {
  id: number;
  appointment_id: number;
  appointment_number: string | null;
  appointment_date: string | null;
  client_name: string;
  client_phone: string | null;
  service_id: number | null;
  service_name: string;
  rating: number;
  comment: string | null;
  is_public: boolean;
  is_featured: boolean;
  created_at: string | null;
  date_formatted: string | null;
}

export interface AdminReviewStats {
  total: number;
  average_rating: number;
  five_star_count: number;
  public_count: number;
  featured_count: number;
  distribution: Record<number, number>;
}

export interface AdminReviewsResponse {
  success: boolean;
  data: AdminReviewItem[];
  stats: AdminReviewStats;
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

@Injectable({
  providedIn: 'root'
})
export class ReviewAdminService {
  private http = inject(HttpClient);
  private baseUrl = `${environment.apiUrl}/admin/reviews`;

  getReviews(filters?: {
    rating?: number | null;
    is_public?: boolean | null;
    is_featured?: boolean | null;
    search?: string;
    page?: number;
    per_page?: number;
  }): Observable<AdminReviewsResponse> {
    let params = new HttpParams();
    if (filters?.rating) params = params.set('rating', filters.rating.toString());
    if (filters?.is_public !== undefined && filters?.is_public !== null) {
      params = params.set('is_public', filters.is_public ? '1' : '0');
    }
    if (filters?.is_featured !== undefined && filters?.is_featured !== null) {
      params = params.set('is_featured', filters.is_featured ? '1' : '0');
    }
    if (filters?.search?.trim()) params = params.set('search', filters.search.trim());
    if (filters?.page) params = params.set('page', filters.page.toString());
    if (filters?.per_page) params = params.set('per_page', filters.per_page.toString());

    return this.http.get<AdminReviewsResponse>(this.baseUrl, { params });
  }

  updateReview(id: number, payload: { is_public?: boolean; is_featured?: boolean }): Observable<{ success: boolean; message: string; data: AdminReviewItem }> {
    return this.http.patch<{ success: boolean; message: string; data: AdminReviewItem }>(`${this.baseUrl}/${id}`, payload);
  }

  deleteReview(id: number): Observable<{ success: boolean; message: string }> {
    return this.http.delete<{ success: boolean; message: string }>(`${this.baseUrl}/${id}`);
  }
}
