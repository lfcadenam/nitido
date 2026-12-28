import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable } from 'rxjs';
import { environment } from '../../../environments/environment';

export interface BotKeywordRule {
  id: string;
  keywords: string;
  response: string;
  is_active: boolean;
}

export interface WhatsAppBotSettings {
  is_enabled: boolean;
  only_trigger_on_keywords: boolean;
  trigger_keywords: string;
  welcome_message: string;
  schedule_info_message: string;
  handoff_message: string;
  fallback_message: string;
  handoff_pause_minutes: number;
  cooldown_seconds: number;
  keyword_rules: BotKeywordRule[];
}

export interface WhatsAppBotStats {
  total_conversations: number;
  human_handoff_count: number;
  bot_replies_today: number;
  total_bot_replies: number;
}

export interface WhatsAppBotSettingsResponse {
  success: boolean;
  data: {
    settings: WhatsAppBotSettings;
    stats: WhatsAppBotStats;
    webhook_url: string;
  };
}

export interface BotSimulationResponse {
  success: boolean;
  data: {
    bot_enabled: boolean;
    intent: string;
    step?: string;
    context?: Record<string, any>;
    type: 'text' | 'buttons' | 'list';
    header: string | null;
    body: string;
    footer: string | null;
    button_label: string | null;
    buttons: Array<{ id: string; title: string }>;
    sections: Array<{
      title: string;
      rows: Array<{ id: string; title: string; description?: string }>;
    }>;
    trigger_handoff: boolean;
  };
}

export interface BotConversationItem {
  id: number;
  phone: string;
  contact_name: string;
  whatsapp_url: string;
  status: 'bot_active' | 'human_handoff';
  is_paused: boolean;
  handoff_until: string | null;
  handoff_until_formatted: string | null;
  unread_handoff: boolean;
  last_message_preview: string | null;
  messages_count: number;
  last_inbound_at: string | null;
  last_activity_formatted: string | null;
}

export interface BotMessageItem {
  id: number;
  direction: 'inbound' | 'outbound';
  message_type: string;
  body: string;
  payload: any;
  created_at: string | null;
  time_formatted: string | null;
}

export interface BotConversationsResponse {
  success: boolean;
  data: BotConversationItem[];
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
export class WhatsAppBotAdminService {
  private http = inject(HttpClient);
  private baseUrl = `${environment.apiUrl}/admin/whatsapp-bot`;

  getSettings(): Observable<WhatsAppBotSettingsResponse> {
    return this.http.get<WhatsAppBotSettingsResponse>(`${this.baseUrl}/settings`);
  }

  updateSettings(settings: WhatsAppBotSettings): Observable<{ success: boolean; message: string; data: any }> {
    return this.http.put<{ success: boolean; message: string; data: any }>(`${this.baseUrl}/settings`, settings);
  }

  simulate(
    text: string,
    interactiveId?: string,
    currentStep?: string | null,
    context?: Record<string, any>
  ): Observable<BotSimulationResponse> {
    const payload: {
      text?: string;
      interactive_id?: string;
      current_step?: string;
      context?: Record<string, any>;
    } = {};
    if (text) payload.text = text;
    if (interactiveId) payload.interactive_id = interactiveId;
    if (currentStep) payload.current_step = currentStep;
    if (context && Object.keys(context).length > 0) payload.context = context;
    return this.http.post<BotSimulationResponse>(`${this.baseUrl}/simulate`, payload);
  }

  getConversations(filters?: {
    status?: 'all' | 'bot_active' | 'human_handoff';
    search?: string;
    page?: number;
    per_page?: number;
  }): Observable<BotConversationsResponse> {
    let params = new HttpParams();
    if (filters?.status) params = params.set('status', filters.status);
    if (filters?.search?.trim()) params = params.set('search', filters.search.trim());
    if (filters?.page) params = params.set('page', filters.page.toString());
    if (filters?.per_page) params = params.set('per_page', filters.per_page.toString());

    return this.http.get<BotConversationsResponse>(`${this.baseUrl}/conversations`, { params });
  }

  getConversationDetail(id: number): Observable<{
    success: boolean;
    data: { conversation: BotConversationItem; messages: BotMessageItem[] };
  }> {
    return this.http.get<{
      success: boolean;
      data: { conversation: BotConversationItem; messages: BotMessageItem[] };
    }>(`${this.baseUrl}/conversations/${id}`);
  }

  togglePause(id: number): Observable<{ success: boolean; message: string; data: BotConversationItem }> {
    return this.http.post<{ success: boolean; message: string; data: BotConversationItem }>(
      `${this.baseUrl}/conversations/${id}/toggle-pause`,
      {}
    );
  }
}
