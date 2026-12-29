import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../../environments/environment';

export interface LoyaltyTransactionItem {
  id: number;
  type: 'earn' | 'redeem' | 'refund' | 'manual_adjust' | string;
  stamps_delta: number;
  rewards_delta: number;
  description: string;
  appointment_number?: string | null;
  appointment_date?: string | null;
  created_at?: string | null;
}

export interface LoyaltyCardAdminItem {
  id: number;
  card_token: string;
  card_url: string;
  customer: {
    id?: number | null;
    name: string;
    phone: string;
    email?: string | null;
  };
  stamps_count: number;
  stamps_per_reward: number;
  stamps_remaining: number;
  available_rewards: number;
  total_stamps_earned: number;
  total_rewards_redeemed: number;
  last_stamp_at?: string | null;
  transactions?: LoyaltyTransactionItem[];
}

export interface LoyaltyAdminKpis {
  total_cards: number;
  total_stamps_earned: number;
  available_rewards_total: number;
  total_rewards_redeemed: number;
}

export interface LoyaltyAdminListResponse {
  success: boolean;
  data: LoyaltyCardAdminItem[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
  kpis: LoyaltyAdminKpis;
  settings?: {
    stamps_per_reward: number;
  };
}

@Injectable({
  providedIn: 'root'
})
export class LoyaltyAdminService {
  private http = inject(HttpClient);
  private apiUrl = `${environment.apiUrl}/admin/loyalty`;

  getCards(params: { search?: string; has_rewards?: boolean; page?: number; per_page?: number } = {}): Observable<LoyaltyAdminListResponse> {
    let httpParams = new HttpParams();
    if (params.search && params.search.trim()) {
      httpParams = httpParams.set('search', params.search.trim());
    }
    if (params.has_rewards) {
      httpParams = httpParams.set('has_rewards', '1');
    }
    if (params.page) {
      httpParams = httpParams.set('page', params.page.toString());
    }
    if (params.per_page) {
      httpParams = httpParams.set('per_page', params.per_page.toString());
    }

    return this.http.get<LoyaltyAdminListResponse>(this.apiUrl, { params: httpParams });
  }

  getCardDetail(id: number): Observable<{ success: boolean; data: LoyaltyCardAdminItem }> {
    return this.http.get<{ success: boolean; data: LoyaltyCardAdminItem }>(`${this.apiUrl}/${id}`);
  }

  adjustCard(
    id: number,
    payload: { stamps_delta: number; rewards_delta?: number; reason: string }
  ): Observable<{ success: boolean; message: string; data: LoyaltyCardAdminItem }> {
    return this.http.post<{ success: boolean; message: string; data: LoyaltyCardAdminItem }>(
      `${this.apiUrl}/${id}/adjust`,
      payload
    );
  }

  updateSettings(stampsPerReward: number): Observable<{ success: boolean; message: string; data: { stamps_per_reward: number } }> {
    return this.http.put<{ success: boolean; message: string; data: { stamps_per_reward: number } }>(
      `${this.apiUrl}/settings`,
      { stamps_per_reward: stampsPerReward }
    );
  }
}
