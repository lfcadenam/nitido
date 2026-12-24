import { Injectable, inject } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { Observable, map } from 'rxjs';
import { environment } from '../../../environments/environment';
import { 
  PlatformAnalytics, 
  SuperTenant, 
  SuperUser,
  EmailTemplatesCatalogData,
  EmailTemplatePreviewResult
} from '../models/super-admin.models';

export * from '../models/super-admin.models';

@Injectable({
  providedIn: 'root'
})
export class SuperAdminService {
  private http = inject(HttpClient);
  private apiUrl = `${environment.apiUrl}/super-admin`;

  /**
   * Obtener métricas y analíticas globales de la plataforma.
   */
  getAnalytics(): Observable<PlatformAnalytics> {
    return this.http.get<{ success: boolean; data: PlatformAnalytics }>(`${this.apiUrl}/analytics`).pipe(
      map(res => res.data)
    );
  }

  /**
   * Listar todos los tenants registrados en Nuvex.
   */
  getTenants(): Observable<SuperTenant[]> {
    return this.http.get<{ success: boolean; data: SuperTenant[] }>(`${this.apiUrl}/tenants`).pipe(
      map(res => res.data || [])
    );
  }

  /**
   * Crear nuevo tenant / salón.
   */
  createTenant(payload: Partial<SuperTenant>): Observable<SuperTenant> {
    return this.http.post<{ success: boolean; data: SuperTenant }>(`${this.apiUrl}/tenants`, payload).pipe(
      map(res => res.data)
    );
  }

  /**
   * Obtener detalle de un tenant / salón.
   */
  getTenant(id: number): Observable<SuperTenant> {
    return this.http.get<{ success: boolean; data: SuperTenant }>(`${this.apiUrl}/tenants/${id}`).pipe(
      map(res => res.data)
    );
  }

  /**
   * Actualizar tenant existente.
   */
  updateTenant(id: number, payload: Partial<SuperTenant>): Observable<SuperTenant> {
    return this.http.put<{ success: boolean; data: SuperTenant }>(`${this.apiUrl}/tenants/${id}`, payload).pipe(
      map(res => res.data)
    );
  }

  /**
   * Listar todos los usuarios del sistema.
   */
  getUsers(): Observable<SuperUser[]> {
    return this.http.get<{ success: boolean; data: any[] }>(`${this.apiUrl}/users`).pipe(
      map(res => (res.data || []).map(u => ({
        id: u.id,
        name: u.name,
        email: u.email,
        phone: u.phone ?? null,
        role: u.role,
        is_active: Boolean(u.is_active),
        tenant_id: u.tenant ? u.tenant.id : (u.tenant_id ?? null),
        tenant_name: u.tenant ? u.tenant.name : (u.tenant_name ?? 'Plataforma Global'),
        tenant_slug: u.tenant ? u.tenant.slug : (u.tenant_slug ?? ''),
        tenant: u.tenant ?? null,
        created_at: u.created_at
      })))
    );
  }

  /**
   * Crear nuevo usuario administrativo o especialista.
   */
  createUser(payload: { name: string; email: string; password: string; role: string; tenant_id?: number | null; is_active?: boolean }): Observable<SuperUser> {
    return this.http.post<{ success: boolean; data: SuperUser }>(`${this.apiUrl}/users`, payload).pipe(
      map(res => res.data)
    );
  }

  /**
   * Actualizar usuario.
   */
  updateUser(id: number, payload: { name?: string; email?: string; password?: string; role?: string; tenant_id?: number | null; is_active?: boolean }): Observable<SuperUser> {
    return this.http.put<{ success: boolean; data: SuperUser }>(`${this.apiUrl}/users/${id}`, payload).pipe(
      map(res => res.data)
    );
  }

  /**
   * Eliminar usuario.
   */
  deleteUser(id: number): Observable<void> {
    return this.http.delete<{ success: boolean }>(`${this.apiUrl}/users/${id}`).pipe(
      map(() => void 0)
    );
  }

  /**
   * Obtener configuración actual de recordatorios del programador.
   */
  getReminderSettings(): Observable<ReminderSettingsData> {
    return this.http.get<{ success: boolean; data: ReminderSettingsData }>(`${this.apiUrl}/reminder-settings`).pipe(
      map(res => res.data)
    );
  }

  /**
   * Actualizar horario y estado de recordatorios.
   */
  updateReminderSettings(payload: { reminder_time: string; is_enabled: boolean; mail_notifications_enabled?: boolean }): Observable<{ success: boolean; message: string; data: any }> {
    return this.http.put<{ success: boolean; message: string; data: any }>(`${this.apiUrl}/reminder-settings`, payload);
  }

  /**
   * Ejecutar recordatorios manualmente bajo demanda.
   */
  triggerManualReminders(payload: { date?: string; force?: boolean }): Observable<{ success: boolean; message: string; output: string }> {
    return this.http.post<{ success: boolean; message: string; output: string }>(`${this.apiUrl}/reminder-settings/trigger-manual`, payload);
  }

  /**
   * Listar historial paginado de ejecuciones del job de recordatorios.
   */
  getReminderJobRuns(page = 1, perPage = 10, source = ''): Observable<PaginatedReminderRunsResponse> {
    let url = `${this.apiUrl}/reminder-runs?page=${encodeURIComponent(page)}&per_page=${encodeURIComponent(perPage)}`;
    if (source) {
      url += `&source=${encodeURIComponent(source)}`;
    }
    return this.http.get<PaginatedReminderRunsResponse>(url);
  }

  /**
   * Listar notificaciones paginadas enviadas en una ejecución específica del job.
   */
  getReminderJobRunNotifications(runId: number, page = 1, perPage = 10): Observable<PaginatedRunNotificationsResponse> {
    const url = `${this.apiUrl}/reminder-runs/${encodeURIComponent(runId)}/notifications?page=${encodeURIComponent(page)}&per_page=${encodeURIComponent(perPage)}`;
    return this.http.get<PaginatedRunNotificationsResponse>(url);
  }

  /**
   * Reenviar manualmente un recordatorio específico desde el historial de ejecución.
   */
  resendReminderLog(logId: number): Observable<{ success: boolean; message: string; whatsapp_message_id?: string | null }> {
    return this.http.post<{ success: boolean; message: string; whatsapp_message_id?: string | null }>(
      `${this.apiUrl}/reminder-logs/${encodeURIComponent(logId)}/resend`,
      {}
    );
  }

  /**
   * Obtener catálogo de plantillas de correo y estado SMTP.
   */
  getEmailTemplates(): Observable<EmailTemplatesCatalogData> {
    return this.http.get<{ success: boolean; data: EmailTemplatesCatalogData }>(`${this.apiUrl}/email-templates`).pipe(
      map(res => res.data)
    );
  }

  /**
   * Obtener previsualización renderizada de una plantilla de correo.
   */
  getEmailTemplatePreview(key: string, appointmentId?: number): Observable<EmailTemplatePreviewResult> {
    let url = `${this.apiUrl}/email-templates/${key}/preview`;
    if (appointmentId) {
      url += `?appointment_id=${appointmentId}`;
    }
    return this.http.get<{ success: boolean; data: EmailTemplatePreviewResult }>(url).pipe(
      map(res => res.data)
    );
  }

  /**
   * Enviar correo de prueba con la plantilla seleccionada.
   */
  sendTestEmail(key: string, email: string, appointmentId?: number): Observable<{ success: boolean; message: string }> {
    return this.http.post<{ success: boolean; message: string }>(`${this.apiUrl}/email-templates/${key}/send-test`, {
      email,
      appointment_id: appointmentId
    });
  }
}

export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  from: number | null;
  to: number | null;
}

export interface ReminderJobRunItem {
  id: number;
  trigger_source: 'cron' | 'manual' | 'cli' | string;
  target_mode: 'tomorrow' | 'next-business-day' | 'date' | 'auto' | string;
  target_date: string | null;
  criterion: string | null;
  forced: boolean;
  status: 'running' | 'completed' | 'failed' | string;
  total_found: number;
  sent_count: number;
  failed_count: number;
  skipped_count: number;
  notifications_count: number;
  output_summary: string | null;
  error_message: string | null;
  started_at: string | null;
  finished_at: string | null;
  duration_ms: number | null;
  triggered_by?: { id: number; name: string; email: string } | null;
}

export interface ReminderJobRunNotificationItem {
  id: number;
  appointment_id: number | null;
  appointment_number: string;
  client_name: string;
  client_phone: string | null;
  client_email: string | null;
  service_name: string | null;
  tenant_name: string | null;
  appointment_date: string;
  start_time: string;
  whatsapp_status: 'confirmed' | 'read' | 'delivered' | 'sent' | 'failed' | 'missing_phone' | 'pending' | string;
  raw_whatsapp_status: string;
  whatsapp_error: string | null;
  whatsapp_message_id?: string | null;
  whatsapp_delivered_at?: string | null;
  mail_sent: boolean;
  notified_at: string | null;
  attendance_confirmed_at: string | null;
}

export interface PaginatedReminderRunsResponse {
  success: boolean;
  data: ReminderJobRunItem[];
  meta: PaginationMeta;
}

export interface PaginatedRunNotificationsResponse {
  success: boolean;
  run: ReminderJobRunItem;
  data: ReminderJobRunNotificationItem[];
  meta: PaginationMeta;
}

export interface RecentReminderItem {
  id: number;
  appointment_number: string;
  client_name: string;
  client_phone: string | null;
  appointment_date: string;
  start_time: string;
  reminder_24h_sent_at: string;
  attendance_confirmed_at: string | null;
  reminder_whatsapp_status?: 'confirmed' | 'sent' | 'failed' | 'missing_phone' | 'pending' | string;
  reminder_whatsapp_error?: string | null;
  tenant?: { id: number; name: string };
  service?: { id: number; name: string };
}

export interface ReminderScheduleItem {
  name: string;
  command: string;
  frequency: string;
  scope: string;
  type: 'weekday' | 'saturday';
}

export interface NextBusinessDayInfo {
  date: string;
  day_name: string;
  is_monday_holiday: boolean;
  holiday_name: string | null;
  pending_count: number;
  total_count: number;
}

export interface ReminderSettingsData {
  reminder_time: string;
  is_enabled: boolean;
  mail_notifications_enabled?: boolean;
  timezone: string;
  pending_tomorrow_count: number;
  total_tomorrow_count: number;
  next_business_day_info?: NextBusinessDayInfo;
  schedules?: ReminderScheduleItem[];
  recent_reminders: RecentReminderItem[];
}
