import { Injectable, inject } from '@angular/core';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Observable, map, catchError, of } from 'rxjs';
import { environment } from '../../../environments/environment';
import { 
  Service, 
  AvailableSlot,
  AvailableDateItem,
  ClientProfile, 
  AppointmentBookingRequest, 
  AppointmentResponse,
  NequiInfoResponse,
  SalonProfile,
  PublicReviewsData,
  AppointmentReviewContext,
  SubmitReviewPayload,
  PublicLoyaltyCard
} from '../models/booking.models';

@Injectable({
  providedIn: 'root'
})
export class ApiService {
  private http = inject(HttpClient);
  private baseUrl = environment.apiUrl;

  getServices(): Observable<Service[]> {
    return this.http.get<{ success?: boolean; data?: Service[] } | Service[]>(`${this.baseUrl}/services`).pipe(
      map(res => {
        let list: Service[] = [];
        if (Array.isArray(res)) list = res;
        else if (res && (res as any).data && Array.isArray((res as any).data)) list = (res as any).data;
        
        return list.map(s => ({
          ...s,
          price: Number(s.price || s.base_price || 0),
          deposit_amount: Number(s.deposit_amount || 0),
          loyalty_stamps: s.loyalty_stamps !== undefined && s.loyalty_stamps !== null ? Number(s.loyalty_stamps) : 1,
          reviews_count: Number(s.reviews_count || 0),
          average_rating: Number(s.average_rating || 0)
        }));
      }),
      catchError(err => {
        console.error('Error fetching services:', err);
        return of([]);
      })
    );
  }

  getAvailableDates(serviceId: number, days: number = 30): Observable<AvailableDateItem[]> {
    const params = new HttpParams()
      .set('service_id', serviceId.toString())
      .set('days', days.toString())
      .set('include_today', '1');

    return this.http.get<{ success?: boolean; data?: { dates?: AvailableDateItem[] } }>(
      `${this.baseUrl}/availability/dates`, { params }
    ).pipe(
      map(res => res?.data?.dates || []),
      catchError(err => {
        console.error('Error fetching available dates:', err);
        return of([]);
      })
    );
  }

  getAvailableSlots(serviceId: number, date: string): Observable<AvailableSlot[]> {
    const params = new HttpParams()
      .set('service_id', serviceId.toString())
      .set('date', date);

    return this.http.get<{ success?: boolean; data?: { slots?: AvailableSlot[] } | AvailableSlot[] } | AvailableSlot[]>(
      `${this.baseUrl}/availability/slots`, { params }
    ).pipe(
      map(res => {
        let slots: AvailableSlot[] = [];
        if (Array.isArray(res)) {
          slots = res;
        } else if (res && (res as any).data) {
          const d = (res as any).data;
          if (Array.isArray(d)) slots = d;
          else if (d.slots && Array.isArray(d.slots)) slots = d.slots;
        }
        return slots;
      }),
      catchError(err => {
        console.error('Error fetching availability slots:', err);
        return of([]);
      })
    );
  }

  lookupClient(phone: string): Observable<ClientProfile | null> {
    const cleanPhone = phone.replace(/\D/g, '');
    if (cleanPhone.length < 7) return of(null);

    const params = new HttpParams().set('phone', cleanPhone);
    return this.http.get<{ success?: boolean; data?: ClientProfile } | ClientProfile>(
      `${this.baseUrl}/clients/lookup`, { params }
    ).pipe(
      map(res => {
        if (res && (res as any).data) return (res as any).data;
        if (res && (res as any).name) return res as ClientProfile;
        return null;
      }),
      catchError(() => of(null))
    );
  }

  getNequiInfo(): Observable<{ account_number: string; account_holder: string; instructions: string }> {
    return this.http.get<NequiInfoResponse>(`${this.baseUrl}/payments/nequi-info`).pipe(
      map(res => {
        const d = res?.data;
        return {
          account_number: d?.account_number || '',
          account_holder: d?.account_holder || d?.holder_name || '',
          instructions: typeof d?.instructions === 'string'
            ? d.instructions
            : (Array.isArray(d?.instructions) ? d.instructions.join(' ') : 'Transfiere el anticipo a este número de Nequi y adjunta el comprobante.')
        };
      }),
      catchError(() => of({
        account_number: '',
        account_holder: '',
        instructions: 'Transfiere el anticipo a este número de Nequi y adjunta el comprobante.'
      }))
    );
  }

  createBooking(request: AppointmentBookingRequest): Observable<AppointmentResponse> {
    const formData = new FormData();
    formData.append('service_id', request.service_id.toString());
    formData.append('date', request.booking_date);
    formData.append('booking_date', request.booking_date);
    const cleanStartTime = (request.start_time || '').trim().substring(0, 5);
    if (cleanStartTime) {
      formData.append('start_time', cleanStartTime);
    }
    formData.append('client_name', request.client_name);
    formData.append('client_phone', request.client_phone.replace(/\D/g, ''));
    if (request.client_email) formData.append('client_email', request.client_email);
    if (request.client_notes) formData.append('client_notes', request.client_notes);
    
    let paymentMethod = request.payment_method as string;
    if (paymentMethod === 'NEQUI') {
      paymentMethod = 'NEQUI_TRANSFER';
    } else if (paymentMethod === 'BOLD') {
      paymentMethod = 'BOLD_ONLINE';
    } else if (paymentMethod === 'CASH') {
      paymentMethod = 'CASH_AT_LOCATION';
    }
    formData.append('payment_method', paymentMethod);
    
    if (request.receipt_file) {
      formData.append('receipt', request.receipt_file);
    }

    if (request.use_loyalty_reward) {
      formData.append('use_loyalty_reward', '1');
    }

    return this.http.post<AppointmentResponse>(`${this.baseUrl}/appointments/book`, formData);
  }

  getSalonProfile(): Observable<SalonProfile> {
    return this.http.get<{ success?: boolean; data?: SalonProfile } | SalonProfile>(`${this.baseUrl}/tenant/profile`).pipe(
      map(res => {
        if (res && (res as any).data) {
          return (res as any).data as SalonProfile;
        }
        return res as SalonProfile;
      }),
      catchError(err => {
        console.warn('Could not fetch salon profile from API, using neutral fallback', err);
        return of({
          name: 'Cita Clave',
          display_name: 'Cita Clave',
          business_type: 'ESTUDIO DE BELLEZA',
          slug: 'salon',
          city: 'Bogotá, Colombia',
          whatsapp_url: '',
          specialties: 'Agenda tus servicios profesionales en línea',
          schedule_summary: 'Lunes a Sábado 8:00 AM - 6:00 PM',
          primary_color: '#8E4D5E',
          working_days: [1, 2, 3, 4, 5, 6]
        } as SalonProfile);
      })
    );
  }

  checkAppointmentStatus(query: string): Observable<{ success: boolean; data?: any; message?: string }> {
    const clean = query.trim();
    return this.http.get<{ success: boolean; data?: any; message?: string }>(`${this.baseUrl}/appointments/status/${encodeURIComponent(clean)}`);
  }

  confirmAttendance(appointmentNumber: string, token?: string, phone?: string): Observable<{ success: boolean; message: string; data?: any }> {
    const clean = appointmentNumber.trim();
    const payload: { token?: string; phone?: string } = {};
    if (token) payload.token = token;
    if (phone) payload.phone = phone;
    return this.http.post<{ success: boolean; message: string; data?: any }>(`${this.baseUrl}/appointments/confirm-attendance/${encodeURIComponent(clean)}`, payload);
  }

  getPublicReviews(limit: number = 9, serviceId?: number): Observable<PublicReviewsData> {
    let params = new HttpParams().set('limit', limit.toString());
    if (serviceId) {
      params = params.set('service_id', serviceId.toString());
    }
    return this.http.get<{ success: boolean; data?: PublicReviewsData }>(`${this.baseUrl}/reviews/public`, { params }).pipe(
      map(res => res?.data || { summary: { average_rating: 0, total_reviews: 0 }, reviews: [] }),
      catchError(() => of({ summary: { average_rating: 0, total_reviews: 0 }, reviews: [] }))
    );
  }

  getServiceReviewsPaginated(serviceId: number, page: number = 1, perPage: number = 5): Observable<PublicReviewsData> {
    const params = new HttpParams()
      .set('service_id', serviceId.toString())
      .set('page', page.toString())
      .set('per_page', perPage.toString());

    return this.http.get<{ success: boolean; data?: PublicReviewsData }>(`${this.baseUrl}/reviews/public`, { params }).pipe(
      map(res => res?.data || {
        summary: { average_rating: 0, total_reviews: 0 },
        reviews: [],
        meta: { current_page: 1, last_page: 1, per_page: perPage, total: 0 }
      }),
      catchError(() => of({
        summary: { average_rating: 0, total_reviews: 0 },
        reviews: [],
        meta: { current_page: 1, last_page: 1, per_page: perPage, total: 0 }
      }))
    );
  }

  getAppointmentReviewContext(appointmentNumber: string, token: string): Observable<{ success: boolean; data?: AppointmentReviewContext; message?: string; code?: string }> {
    const clean = appointmentNumber.trim();
    const params = new HttpParams().set('token', token.trim());
    return this.http.get<{ success: boolean; data?: AppointmentReviewContext; message?: string; code?: string }>(
      `${this.baseUrl}/reviews/appointment/${encodeURIComponent(clean)}`,
      { params }
    );
  }

  submitAppointmentReview(appointmentNumber: string, payload: SubmitReviewPayload): Observable<{ success: boolean; message: string; data?: any }> {
    const clean = appointmentNumber.trim();
    return this.http.post<{ success: boolean; message: string; data?: any }>(
      `${this.baseUrl}/reviews/appointment/${encodeURIComponent(clean)}`,
      payload
    );
  }

  getLoyaltyCardByToken(token: string): Observable<{ success: boolean; data?: PublicLoyaltyCard; message?: string }> {
    const clean = token.trim();
    return this.http.get<{ success: boolean; data?: PublicLoyaltyCard; message?: string }>(
      `${this.baseUrl}/loyalty/card/${encodeURIComponent(clean)}`
    );
  }

  lookupLoyaltyCardByPhone(phone: string): Observable<{ success: boolean; data?: PublicLoyaltyCard; message?: string }> {
    const clean = phone.replace(/\D/g, '');
    const params = new HttpParams().set('phone', clean);
    return this.http.get<{ success: boolean; data?: PublicLoyaltyCard; message?: string }>(
      `${this.baseUrl}/loyalty/lookup`,
      { params }
    );
  }
}
