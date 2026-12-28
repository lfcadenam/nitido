import { Component, OnInit, signal, computed, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { RouterModule } from '@angular/router';
import { AuthService } from '../../../core/services/auth.service';
import { AppointmentAdminService, CreateAppointmentPayload } from '../../../core/services/appointment-admin.service';
import { ServiceAdminService, AdminServiceItem } from '../../../core/services/service-admin.service';
import { AdminAppointment, AppointmentStatus } from '../../../core/models/admin-appointment.models';
import {
  APPOINTMENT_STATUS_PRESENTATIONS,
  getAppointmentStatusBadgeClass,
  getAppointmentStatusLabel
} from '../../../core/models/appointment-status-presentation';
import { NuvexNotificationService } from '../../../core/services/nuvex-notification.service';
import { AdminNavigationService } from '../../../core/services/admin-navigation.service';
import { Time12hPipe } from '../../../core/pipes/time12h.pipe';

@Component({
  selector: 'app-admin-appointments',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterModule, Time12hPipe],
  templateUrl: './admin-appointments.component.html',
  styleUrls: ['./admin-appointments.component.css']
})
export class AdminAppointmentsComponent implements OnInit {
  private authService = inject(AuthService);
  private appointmentService = inject(AppointmentAdminService);
  private serviceAdminService = inject(ServiceAdminService);
  private nuvexNotify = inject(NuvexNotificationService);
  private nav = inject(AdminNavigationService);

  readonly currentUser = this.authService.currentUser;
  readonly currentTenant = this.authService.currentTenant;
  readonly salonTitle = computed(() => this.currentTenant()?.name || 'Paola Aguilera');
  readonly appointmentStatusPresentations = APPOINTMENT_STATUS_PRESENTATIONS;

  // Tabla completa de Citas
  readonly tableAppointments = signal<AdminAppointment[]>([]);
  readonly tableCitasPage = signal<number>(1);
  readonly tableCitasPerPage = signal<number>(10);
  readonly tableCitasTotalPages = signal<number>(1);
  readonly tableCitasTotalItems = signal<number>(0);
  readonly tableCitasStatusFilter = signal<string>('all');
  readonly tableCitasSearch = signal<string>('');
  readonly isLoadingTableCitas = signal<boolean>(false);

  // Detalle & Edición de Cita Seleccionada
  readonly selectedAppointment = signal<AdminAppointment | null>(null);
  readonly isEditingAppointment = signal<boolean>(false);
  readonly editServiceId = signal<number | null>(null);
  readonly editAppointmentDate = signal<string>('');
  readonly editStartTime = signal<string>('');
  readonly editEndTime = signal<string>('');
  readonly editClientName = signal<string>('');
  readonly editClientPhone = signal<string>('');
  readonly editTotalAmount = signal<number>(0);
  readonly editDepositPaid = signal<number>(0);
  readonly editStatus = signal<string>('CONFIRMED');
  readonly editAdminNotes = signal<string>('');
  readonly isSavingAppointmentEdit = signal<boolean>(false);
  readonly isCancellingAppointment = signal<boolean>(false);
  readonly editAppointmentError = signal<string | null>(null);

  readonly servicesList = signal<AdminServiceItem[]>([]);

  ngOnInit(): void {
    this.loadTableAppointments(1);
    this.loadServices();
  }

  loadServices(): void {
    this.serviceAdminService.getServices(true).subscribe({
      next: (svcs) => this.servicesList.set(svcs),
      error: (err) => console.warn('Error al precargar servicios:', err)
    });
  }

  loadTableAppointments(page: number = 1): void {
    this.isLoadingTableCitas.set(true);
    const statusVal = this.tableCitasStatusFilter();

    this.appointmentService.getAppointments({
      page,
      per_page: this.tableCitasPerPage(),
      status: statusVal !== 'all' ? statusVal : undefined,
      search: this.tableCitasSearch().trim() || undefined,
      order_dir: 'desc'
    }).subscribe({
      next: (res) => {
        this.tableAppointments.set(res.data || []);
        if (res.meta) {
          this.tableCitasPage.set(res.meta.current_page || page);
          this.tableCitasTotalPages.set(res.meta.last_page || 1);
          this.tableCitasTotalItems.set(res.meta.total || (res.data?.length ?? 0));
        } else {
          this.tableCitasPage.set(page);
          this.tableCitasTotalPages.set(1);
          this.tableCitasTotalItems.set(res.data?.length ?? 0);
        }
        this.isLoadingTableCitas.set(false);
      },
      error: (err) => {
        this.isLoadingTableCitas.set(false);
        console.error('Error al cargar tabla de citas:', err);
      }
    });
  }

  onTableSearchChange(term: string): void {
    this.tableCitasSearch.set(term);
    this.loadTableAppointments(1);
  }

  setTableStatusFilter(status: string): void {
    this.tableCitasStatusFilter.set(status);
    this.loadTableAppointments(1);
  }

  setTableCitasPage(page: number): void {
    if (page >= 1 && page <= this.tableCitasTotalPages() && page !== this.tableCitasPage()) {
      this.loadTableAppointments(page);
    }
  }

  setTableCitasPerPage(perPage: number): void {
    this.tableCitasPerPage.set(perPage);
    this.loadTableAppointments(1);
  }

  openDetailModal(apt: AdminAppointment): void {
    this.selectedAppointment.set(apt);
  }

  closeDetailModal(): void {
    this.selectedAppointment.set(null);
    this.isEditingAppointment.set(false);
    this.editAppointmentError.set(null);
  }

  startEditingSelectedAppointment(): void {
    const apt = this.selectedAppointment();
    if (!apt) return;

    this.editServiceId.set(apt.service?.id || null);
    this.editAppointmentDate.set(apt.date);
    this.editStartTime.set(apt.start_time ? apt.start_time.substring(0, 5) : '08:00');
    this.editEndTime.set(apt.end_time ? apt.end_time.substring(0, 5) : '09:00');
    this.editClientName.set(apt.client.name);
    this.editClientPhone.set(apt.client.phone);
    this.editTotalAmount.set(apt.financials?.total_amount || 0);
    this.editDepositPaid.set(apt.financials?.deposit_paid || 0);
    this.editStatus.set(apt.status);
    this.editAdminNotes.set(apt.notes?.admin_notes || '');
    this.editAppointmentError.set(null);
    this.isEditingAppointment.set(true);
  }

  cancelEditingSelectedAppointment(): void {
    this.isEditingAppointment.set(false);
    this.editAppointmentError.set(null);
  }

  onEditServiceChange(serviceId: any): void {
    const numId = Number(serviceId);
    this.editServiceId.set(numId);
    const svc = this.servicesList().find(s => s.id === numId);
    if (svc) {
      if (this.editStartTime()) {
        const [h, m] = this.editStartTime().split(':').map(n => parseInt(n, 10) || 0);
        const totalMin = h * 60 + m + (svc.duration_minutes || 60);
        const endH = Math.floor(totalMin / 60) % 24;
        const endM = totalMin % 60;
        this.editEndTime.set(`${endH.toString().padStart(2, '0')}:${endM.toString().padStart(2, '0')}`);
      }
      if (!this.editTotalAmount() || this.editTotalAmount() === 0) {
        this.editTotalAmount.set(svc.base_price || 0);
      }
    }
  }

  onEditStartTimeChange(startTime: string): void {
    this.editStartTime.set(startTime);
    const svc = this.servicesList().find(s => s.id === Number(this.editServiceId()));
    const dur = svc?.duration_minutes || 60;
    if (startTime && startTime.includes(':')) {
      const [h, m] = startTime.split(':').map(n => parseInt(n, 10) || 0);
      const totalMin = h * 60 + m + dur;
      const endH = Math.floor(totalMin / 60) % 24;
      const endM = totalMin % 60;
      this.editEndTime.set(`${endH.toString().padStart(2, '0')}:${endM.toString().padStart(2, '0')}`);
    }
  }

  saveEditedAppointment(): void {
    const apt = this.selectedAppointment();
    if (!apt) return;

    if (!this.editClientName().trim() || !this.editClientPhone().trim()) {
      this.editAppointmentError.set('El nombre y teléfono de la clienta son obligatorios.');
      return;
    }

    if (!this.editAppointmentDate() || !this.editStartTime()) {
      this.editAppointmentError.set('Debes indicar fecha y hora de inicio.');
      return;
    }

    this.isSavingAppointmentEdit.set(true);
    this.editAppointmentError.set(null);

    const payload: Partial<CreateAppointmentPayload> = {
      client_name: this.editClientName().trim(),
      client_phone: this.editClientPhone().trim(),
      appointment_date: this.editAppointmentDate(),
      start_time: this.editStartTime(),
      end_time: this.editEndTime(),
      service_id: Number(this.editServiceId()) || apt.service.id,
      total_amount: Number(this.editTotalAmount()) || 0,
      deposit_paid: Number(this.editDepositPaid()) || 0,
      status: this.editStatus() as AppointmentStatus,
      admin_notes: this.editAdminNotes()
    };

    this.appointmentService.updateAppointment(apt.id, payload).subscribe({
      next: (updatedApt) => {
        this.isSavingAppointmentEdit.set(false);
        this.isEditingAppointment.set(false);
        this.selectedAppointment.set(updatedApt);
        this.loadTableAppointments(this.tableCitasPage());
        this.nuvexNotify.success('Cita actualizada', 'Los cambios en la cita fueron guardados exitosamente.');
      },
      error: (err) => {
        this.isSavingAppointmentEdit.set(false);
        if (err.status === 422 && err.error?.message) {
          this.editAppointmentError.set(err.error.message);
        } else {
          this.editAppointmentError.set('No se pudo actualizar la cita. Verifica que no haya conflictos de horario.');
        }
      }
    });
  }

  async approveNequi(apt: AdminAppointment): Promise<void> {
    const ok = await this.nuvexNotify.confirm({
      title: '¿Aprobar comprobante Nequi?',
      subtitle: `Comprobante de abono para la cita #${apt.appointment_number}`,
      message: `¿Confirmas que recibiste el abono de ${this.formatCurrency(apt.financials?.deposit_paid || 0)} en tu cuenta de Nequi? La cita pasará a estado CONFIRMADA y se notificará a la clienta.`,
      variant: 'primary',
      icon: 'check',
      confirmText: 'Sí, Aprobar Abono',
      cancelText: 'Cancelar'
    });
    if (!ok) return;

    this.appointmentService.approveNequi(apt.id).subscribe({
      next: (updated: AdminAppointment) => {
        this.nuvexNotify.success('Abono confirmado', 'El comprobante Nequi fue aprobado con éxito.');
        this.selectedAppointment.set(updated);
        this.loadTableAppointments(this.tableCitasPage());
      },
      error: (err: any) => {
        console.error('Error al aprobar Nequi:', err);
        this.nuvexNotify.error('Error al validar comprobante', err?.error?.message || 'Error al validar comprobante.');
      }
    });
  }

  updateStatus(apt: AdminAppointment, newStatus: string): void {
    this.appointmentService.updateStatus(apt.id, newStatus as AppointmentStatus).subscribe({
      next: (updated: AdminAppointment) => {
        this.selectedAppointment.set(updated);
        this.loadTableAppointments(this.tableCitasPage());
        this.nuvexNotify.success('Estado actualizado', `La cita #${apt.appointment_number} ahora está en estado ${newStatus}.`);
      },
      error: (err: any) => {
        console.error('Error al actualizar estado:', err);
        this.nuvexNotify.error('Error al cambiar estado', err?.error?.message || 'No fue posible actualizar el estado.');
      }
    });
  }

  isSendingReviewInvite = signal<boolean>(false);

  sendReviewInvitation(apt: AdminAppointment): void {
    if (this.isSendingReviewInvite()) return;
    this.isSendingReviewInvite.set(true);

    this.appointmentService.resendWhatsApp(apt.id).subscribe({
      next: (res) => {
        this.isSendingReviewInvite.set(false);
        if (res?.success) {
          this.nuvexNotify.success('Invitación enviada', res.message || `Mensaje de calificación enviado a ${apt.client.name}.`);
        } else {
          this.nuvexNotify.error('No se pudo enviar', res?.message || 'No se pudo entregar el mensaje por WhatsApp.');
        }
      },
      error: (err: any) => {
        this.isSendingReviewInvite.set(false);
        this.nuvexNotify.error('Error al enviar', err?.error?.message || 'No se pudo enviar la invitación de calificación.');
      }
    });
  }

  openWhatsAppChat(phone: string, clientName: string, date?: string, time?: string, service?: string): void {
    const cleanPhone = phone.replace(/\D/g, '');
    const fullPhone = cleanPhone.startsWith('57') ? cleanPhone : `57${cleanPhone}`;
    let msg = `¡Hola ${clientName}! Te saludamos desde ${this.salonTitle()}.`;
    if (date && time && service) {
      const formattedTime = this.formatTime12h(time);
      msg += ` Te escribimos respecto a tu cita de ${service} programada para el día ${date} a las ${formattedTime}.`;
    }
    const url = `https://wa.me/${fullPhone}?text=${encodeURIComponent(msg)}`;
    window.open(url, '_blank');
  }

  private formatTime12h(raw?: string): string {
    if (!raw) return '';
    if (/\b(am|pm)\b/i.test(raw)) return raw.replace(/\b(am|pm)\b/i, (m) => m.toUpperCase());
    const parts = raw.split(':');
    if (parts.length < 2) return raw;
    const h = parseInt(parts[0], 10);
    const m = parseInt(parts[1], 10);
    if (isNaN(h) || isNaN(m)) return raw;
    const period = h >= 12 ? 'PM' : 'AM';
    const h12 = h % 12 || 12;
    return `${h12}:${String(m).padStart(2, '0')} ${period}`;
  }

  formatCurrency(amount: number): string {
    return new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(amount);
  }

  readonly Math = Math;

  updateAppointmentStatus(target: AdminAppointment | number, newStatus: string): void {
    const id = typeof target === 'number' ? target : target.id;
    const num = typeof target === 'number' ? `#${id}` : `#${target.appointment_number}`;
    this.appointmentService.updateStatus(id, newStatus as AppointmentStatus).subscribe({
      next: (updated: AdminAppointment) => {
        this.selectedAppointment.set(updated);
        this.loadTableAppointments(this.tableCitasPage());
        this.nuvexNotify.success('Estado actualizado', `La cita ${num} ahora está en estado ${newStatus}.`);
      },
      error: (err: any) => {
        console.error('Error al actualizar estado:', err);
        this.nuvexNotify.error('Error al cambiar estado', err?.error?.message || 'No fue posible actualizar el estado.');
      }
    });
  }

  async cancelAppointment(apt: AdminAppointment): Promise<void> {
    if (this.isCancellingAppointment()) return;

    const ok = await this.nuvexNotify.confirm({
      title: 'Cancelar Cita',
      subtitle: `Cita #${apt.appointment_number} • ${apt.client.name}`,
      message: '¿Estás segura de cancelar esta cita? El horario quedará disponible nuevamente en la agenda.',
      variant: 'danger',
      icon: 'alert',
      details: [
        { label: 'Clienta', value: apt.client.name },
        { label: 'Servicio', value: apt.service.name },
        { label: 'Fecha y Hora', value: `${apt.date} • ${this.formatTime12h(apt.start_time)}` }
      ],
      confirmText: 'Sí, Cancelar Cita',
      cancelText: 'Volver'
    });
    if (!ok) return;

    this.isCancellingAppointment.set(true);
    this.appointmentService.updateStatus(apt.id, 'CANCELLED').subscribe({
      next: () => {
        this.loadTableAppointments(this.tableCitasPage());
        this.isCancellingAppointment.set(false);
        this.closeDetailModal();
        this.nuvexNotify.success('Cita cancelada', `La cita #${apt.appointment_number} de ${apt.client.name} fue cancelada.`);
      },
      error: (err: any) => {
        console.error('Error al cancelar cita:', err);
        this.isCancellingAppointment.set(false);
        this.nuvexNotify.error('Error al cancelar cita', err?.error?.message || 'No fue posible cancelar la cita.');
      }
    });
  }

  getStatusBadgeClass(status: string, attendanceConfirmedAt?: string | null): string {
    return getAppointmentStatusBadgeClass(status, attendanceConfirmedAt);
  }

  getStatusLabel(status: string): string {
    return getAppointmentStatusLabel(status);
  }

  getMin(a: number, b: number): number {
    return Math.min(a, b);
  }

  getPageNumbers(current: number, total: number): number[] {
    const pages: number[] = [];
    const maxVisible = 5;
    let start = Math.max(1, current - Math.floor(maxVisible / 2));
    let end = Math.min(total, start + maxVisible - 1);
    if (end - start + 1 < maxVisible) {
      start = Math.max(1, end - maxVisible + 1);
    }
    for (let i = start; i <= end; i++) {
      pages.push(i);
    }
    return pages;
  }

  openNewAppointmentModal(): void {
    this.nav.triggerNewAppointment();
  }
}
