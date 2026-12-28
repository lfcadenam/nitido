import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, finalize, map, of, tap } from 'rxjs';
import { environment } from '../../../environments/environment';
import { AdminAppointment, AppointmentStatus } from '../models/admin-appointment.models';

export * from '../models/admin-appointment.models';

export interface AppointmentFilterParams {
  date?: string;
  start_date?: string;
  end_date?: string;
  status?: string;
  service_id?: number;
  search?: string;
  all?: boolean;
  exclude_cancelled?: boolean;
  per_page?: number;
  page?: number;
  order_dir?: 'asc' | 'desc';
  bypass_cache?: boolean;
}

export interface CreateAppointmentPayload {
  service_id: number;
  service_ids?: number[];
  appointment_date: string;
  start_time: string;
  end_time?: string;
  client_name: string;
  client_phone: string;
  client_email?: string;
  deposit_paid?: number;
  deposit_amount?: number;
  total_amount?: number;
  status?: AppointmentStatus;
  payment_method?: string;
  admin_notes?: string;
  client_notes?: string;
}

@Injectable({
  providedIn: 'root'
})
export class AppointmentAdminService {
  private http = inject(HttpClient);
  private apiUrl = `${environment.apiUrl}/admin/appointments`;

  // Caché en memoria para navegación instantánea entre semanas/meses (TTL 60s)
  private cache = new Map<string, { data: { data: AdminAppointment[]; meta?: any }; timestamp: number }>();
  private readonly CACHE_TTL_MS = 60000;

  clearCache(): void {
    this.cache.clear();
  }

  /**
   * Listar citas con filtros avanzados y soporte de caché en memoria.
   */
  getAppointments(filters: AppointmentFilterParams = {}): Observable<{ data: AdminAppointment[]; meta?: any }> {
    const { bypass_cache, ...cleanFilters } = filters;
    const cacheKey = JSON.stringify(cleanFilters);
    const cached = this.cache.get(cacheKey);

    if (!bypass_cache && cached && (Date.now() - cached.timestamp < this.CACHE_TTL_MS)) {
      return of(cached.data);
    }

    let params = new HttpParams();

    if (filters.date) params = params.set('date', filters.date);
    if (filters.start_date) params = params.set('start_date', filters.start_date);
    if (filters.end_date) params = params.set('end_date', filters.end_date);
    if (filters.status && filters.status !== 'all') params = params.set('status', filters.status);
    if (filters.service_id) params = params.set('service_id', filters.service_id.toString());
    if (filters.search) params = params.set('search', filters.search);
    if (filters.all) params = params.set('all', '1');
    if (filters.exclude_cancelled) params = params.set('exclude_cancelled', '1');
    if (filters.per_page) params = params.set('per_page', filters.per_page.toString());
    if (filters.page) params = params.set('page', filters.page.toString());
    if (filters.order_dir) params = params.set('order_dir', filters.order_dir);

    return this.http.get<{ success: boolean; data: AdminAppointment[]; meta?: any }>(this.apiUrl, { params }).pipe(
      map(res => ({
        data: res.data || [],
        meta: res.meta
      })),
      tap(result => {
        this.cache.set(cacheKey, { data: result, timestamp: Date.now() });
      })
    );
  }

  /**
   * Consultar detalle de una cita por ID.
   */
  getAppointment(id: number): Observable<AdminAppointment> {
    return this.http.get<{ success: boolean; data: AdminAppointment }>(`${this.apiUrl}/${id}`).pipe(
      map(res => res.data)
    );
  }

  /**
   * Agendar nueva cita interna con validación de conflictos e invalidación de caché.
   */
  createAppointment(payload: CreateAppointmentPayload): Observable<AdminAppointment> {
    return this.http.post<{ success: boolean; data: AdminAppointment }>(this.apiUrl, payload).pipe(
      finalize(() => this.clearCache()),
      map(res => res.data)
    );
  }

  /**
   * Modificar datos de una cita existente e invalidar caché.
   */
  updateAppointment(id: number, payload: Partial<CreateAppointmentPayload>): Observable<AdminAppointment> {
    return this.http.put<{ success: boolean; data: AdminAppointment }>(`${this.apiUrl}/${id}`, payload).pipe(
      finalize(() => this.clearCache()),
      map(res => res.data)
    );
  }

  /**
   * Transición de estado de cita e invalidar caché.
   */
  updateStatus(id: number, status: AppointmentStatus, cancellationReason?: string): Observable<AdminAppointment> {
    return this.http.patch<{ success: boolean; data: AdminAppointment }>(`${this.apiUrl}/${id}/status`, {
      status,
      cancellation_reason: cancellationReason
    }).pipe(
      tap(() => this.clearCache()),
      map(res => res.data)
    );
  }

  /**
   * Validar y confirmar comprobante de transferencia Nequi e invalidar caché.
   */
  approveNequi(id: number, depositPaid?: number, notes?: string): Observable<AdminAppointment> {
    return this.http.post<{ success: boolean; data: AdminAppointment }>(`${this.apiUrl}/${id}/approve-nequi`, {
      deposit_paid: depositPaid,
      notes
    }).pipe(
      tap(() => this.clearCache()),
      map(res => res.data)
    );
  }

  /**
   * Rechazar comprobante de transferencia Nequi e invalidar caché.
   */
  rejectNequi(id: number, reason?: string): Observable<AdminAppointment> {
    return this.http.post<{ success: boolean; data: AdminAppointment }>(`${this.apiUrl}/${id}/reject-nequi`, {
      reason
    }).pipe(
      tap(() => this.clearCache()),
      map(res => res.data)
    );
  }

  /**
   * Reenviar notificación de WhatsApp según el estado actual de la cita (en COMPLETED envía invitación a calificar).
   */
  resendWhatsApp(id: number): Observable<{ success: boolean; message: string }> {
    return this.http.post<{ success: boolean; message: string }>(`${this.apiUrl}/${id}/resend-whatsapp`, {});
  }
}

