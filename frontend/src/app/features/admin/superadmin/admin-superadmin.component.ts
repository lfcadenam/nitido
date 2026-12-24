import { Component, OnInit, signal, computed, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { FormsModule } from '@angular/forms';
import { RouterModule, ActivatedRoute } from '@angular/router';
import { DomSanitizer, SafeHtml } from '@angular/platform-browser';
import { AuthService } from '../../../core/services/auth.service';
import { 
  SuperAdminService, 
  PlatformAnalytics, 
  SuperTenant, 
  SuperUser,
  ReminderSettingsData,
  ReminderJobRunItem,
  ReminderJobRunNotificationItem,
  PaginationMeta,
  EmailTemplatesCatalogData,
  EmailTemplateItem,
  EmailTemplatePreviewResult,
  SmtpStatusInfo,
  RecentAppointmentPreviewItem
} from '../../../core/services/super-admin.service';
import { NuvexNotificationService } from '../../../core/services/nuvex-notification.service';
import { Time12hPipe } from '../../../core/pipes/time12h.pipe';

@Component({
  selector: 'app-admin-superadmin',
  standalone: true,
  imports: [CommonModule, FormsModule, RouterModule, Time12hPipe],
  templateUrl: './admin-superadmin.component.html',
  styleUrls: ['./admin-superadmin.component.css']
})
export class AdminSuperAdminComponent implements OnInit {
  private authService = inject(AuthService);
  private superAdminService = inject(SuperAdminService);
  private nuvexNotify = inject(NuvexNotificationService);
  private route = inject(ActivatedRoute);
  private sanitizer = inject(DomSanitizer);

  readonly isSuperAdmin = this.authService.isSuperAdmin;
  readonly activeTab = signal<'all' | 'tenants' | 'users' | 'reminders' | 'emails'>('all');

  readonly superAnalytics = signal<PlatformAnalytics | null>(null);
  readonly superTenants = signal<SuperTenant[]>([]);
  readonly superUsers = signal<SuperUser[]>([]);

  // Estado de Plantillas de Correo Electrónico
  readonly emailTemplatesData = signal<EmailTemplatesCatalogData | null>(null);
  readonly selectedTemplateKey = signal<string>('reminder-24h');
  readonly previewDevice = signal<'desktop' | 'mobile'>('desktop');
  readonly selectedAppointmentId = signal<number | null>(null);
  readonly previewHtml = signal<string>('');
  readonly previewSubject = signal<string>('');
  readonly isLoadingPreview = signal<boolean>(false);
  readonly testEmailAddress = signal<string>('admin@nuvex-tecnologia.com');
  readonly isSendingTestEmail = signal<boolean>(false);

  readonly safePreviewHtml = computed(() => {
    return this.sanitizer.bypassSecurityTrustHtml(this.previewHtml());
  });

  // Estado del Programador de Recordatorios
  readonly reminderSettings = signal<ReminderSettingsData | null>(null);
  readonly reminderTime = signal<string>('10:00');
  readonly isReminderEnabled = signal<boolean>(true);
  readonly isMailNotificationsEnabled = signal<boolean>(false);
  readonly isSavingReminder = signal<boolean>(false);

  // Disparo manual
  readonly manualDate = signal<string>('');
  readonly manualForce = signal<boolean>(false);
  readonly isExecutingManual = signal<boolean>(false);
  readonly manualOutput = signal<string | null>(null);

  // Historial paginado de ejecuciones del job de recordatorios
  readonly reminderJobRuns = signal<ReminderJobRunItem[]>([]);
  readonly runsMeta = signal<PaginationMeta | null>(null);
  readonly runsPage = signal<number>(1);
  readonly runsPerPage = signal<number>(10);
  readonly runsSourceFilter = signal<string>('');
  readonly isLoadingRuns = signal<boolean>(false);

  // Modal de detalle de notificaciones por ejecución (paginado)
  readonly showRunNotificationsModal = signal<boolean>(false);
  readonly selectedReminderRun = signal<ReminderJobRunItem | null>(null);
  readonly runNotifications = signal<ReminderJobRunNotificationItem[]>([]);
  readonly runNotificationsMeta = signal<PaginationMeta | null>(null);
  readonly runNotificationsPage = signal<number>(1);
  readonly runNotificationsPerPage = signal<number>(10);
  readonly isLoadingRunNotifications = signal<boolean>(false);

  readonly showTenantModal = signal<boolean>(false);
  readonly editingTenant = signal<SuperTenant | null>(null);
  readonly tenantModalTab = signal<'identity' | 'location' | 'payments' | 'whatsapp' | 'subscription'>('identity');
  readonly isSavingTenant = signal<boolean>(false);
  readonly showBoldSecret = signal<boolean>(false);
  readonly showMetaToken = signal<boolean>(false);

  tenantForm = this.getEmptyTenantForm();

  private getEmptyTenantForm() {
    return {
      name: '',
      short_name: '',
      business_type: 'ESTUDIO DE BELLEZA',
      slug: '',
      domain: '',
      logo_path: '',
      primary_color: '#0d9488',
      whatsapp_number: '',
      phone: '',
      email: '',
      city: 'Bogotá',
      address: '',
      schedule_summary: 'Lunes a Sábado 8:00 AM - 6:00 PM | Almuerzo 1:00 PM - 2:00 PM',
      specialties: 'Pestañas · Cejas · Faciales · Micropigmentación',
      nequi_phone: '',
      nequi_account_holder: '',
      nequi_account_type: 'Personal',
      bold_api_key: '',
      bold_secret_key: '',
      whatsapp_driver: 'meta',
      meta_phone_number_id: '',
      meta_waba_id: '',
      meta_verify_token: 'nuvex_meta_verify_2026',
      meta_access_token: '',
      plan_name: 'Pro Salon',
      subscription_status: 'active',
      max_appointments_per_month: 500,
      is_active: true
    };
  }

  readonly showUserModal = signal<boolean>(false);
  readonly editingUser = signal<SuperUser | null>(null);
  userForm = {
    name: '',
    email: '',
    password: '',
    role: 'ADMIN',
    tenant_id: null as number | null
  };

  ngOnInit(): void {
    if (this.isSuperAdmin()) {
      this.loadSuperAdminData();
      this.loadReminderSettings();

      // Fecha de mañana por defecto para el disparador manual
      const tomorrow = new Date();
      tomorrow.setDate(tomorrow.getDate() + 1);
      this.manualDate.set(tomorrow.toISOString().split('T')[0]);

      this.route.queryParamMap.subscribe(params => {
        const tab = params.get('tab');
        if (tab === 'tenants' || tab === 'users' || tab === 'reminders' || tab === 'emails') {
          this.activeTab.set(tab);
          if (tab === 'reminders') {
            this.loadReminderSettings();
          } else if (tab === 'emails') {
            this.loadEmailTemplates();
          }
        } else {
          this.activeTab.set('all');
        }
      });
    }
  }

  get selectedEmailTemplate(): EmailTemplateItem | undefined {
    return this.emailTemplatesData()?.templates.find(t => t.id === this.selectedTemplateKey());
  }

  setActiveTab(tab: 'all' | 'tenants' | 'users' | 'reminders' | 'emails'): void {
    this.activeTab.set(tab);
    if (tab === 'reminders') {
      this.loadReminderSettings();
    } else if (tab === 'emails') {
      this.loadEmailTemplates();
    }
  }

  loadEmailTemplates(): void {
    this.superAdminService.getEmailTemplates().subscribe({
      next: (data) => {
        this.emailTemplatesData.set(data);
        if (this.selectedAppointmentId() === null && data.recent_appointments?.length > 0) {
          this.selectedAppointmentId.set(data.recent_appointments[0].id);
        }
        if (data.smtp?.from_address && (!this.testEmailAddress() || this.testEmailAddress() === 'admin@nuvex-tecnologia.com')) {
          this.testEmailAddress.set(data.smtp.from_address);
        }
        this.loadEmailPreview();
      },
      error: (err) => console.error('Error al cargar catálogo de plantillas de correo:', err)
    });
  }

  selectEmailTemplate(key: string): void {
    this.selectedTemplateKey.set(key);
    this.loadEmailPreview();
  }

  setPreviewDevice(device: 'desktop' | 'mobile'): void {
    this.previewDevice.set(device);
  }

  onSelectAppointmentForPreview(event: Event): void {
    const val = (event.target as HTMLSelectElement).value;
    this.selectedAppointmentId.set(val ? Number(val) : null);
    this.loadEmailPreview();
  }

  loadEmailPreview(): void {
    this.isLoadingPreview.set(true);
    this.superAdminService.getEmailTemplatePreview(this.selectedTemplateKey(), this.selectedAppointmentId() ?? undefined).subscribe({
      next: (res) => {
        this.isLoadingPreview.set(false);
        this.previewHtml.set(res.html);
        this.previewSubject.set(res.subject);
      },
      error: (err) => {
        this.isLoadingPreview.set(false);
        console.error('Error al cargar previsualización de correo:', err);
      }
    });
  }

  sendTestEmail(): void {
    const email = this.testEmailAddress().trim();
    if (!email) {
      this.nuvexNotify.error('Correo requerido', 'Ingresa una dirección de correo para la prueba.');
      return;
    }

    this.isSendingTestEmail.set(true);
    this.superAdminService.sendTestEmail(this.selectedTemplateKey(), email, this.selectedAppointmentId() ?? undefined).subscribe({
      next: (res) => {
        this.isSendingTestEmail.set(false);
        this.nuvexNotify.success('Correo enviado', res.message || 'El correo ha sido despachado exitosamente.');
      },
      error: (err) => {
        this.isSendingTestEmail.set(false);
        this.nuvexNotify.error('Fallo de envío', err?.error?.message || 'No fue posible despachar el correo de prueba.');
      }
    });
  }

  loadSuperAdminData(): void {
    this.superAdminService.getAnalytics().subscribe({
      next: (res) => this.superAnalytics.set(res),
      error: (err) => console.error('Error al cargar analíticas SuperAdmin:', err)
    });

    this.superAdminService.getTenants().subscribe({
      next: (res) => this.superTenants.set(res),
      error: (err) => console.error('Error al cargar tenants:', err)
    });

    this.superAdminService.getUsers().subscribe({
      next: (res) => this.superUsers.set(res),
      error: (err) => console.error('Error al cargar usuarios:', err)
    });
  }

  openCreateTenantModal(): void {
    this.editingTenant.set(null);
    this.tenantModalTab.set('identity');
    this.tenantForm = this.getEmptyTenantForm();
    this.showBoldSecret.set(false);
    this.showMetaToken.set(false);
    this.showTenantModal.set(true);
  }

  openEditTenantModal(tenant: SuperTenant): void {
    this.editingTenant.set(tenant);
    this.tenantModalTab.set('identity');
    this.tenantForm = {
      name: tenant.name || '',
      short_name: tenant.short_name || '',
      business_type: tenant.business_type || 'ESTUDIO DE BELLEZA',
      slug: tenant.slug || '',
      domain: tenant.domain || '',
      logo_path: tenant.logo_path || '',
      primary_color: tenant.primary_color || '#0d9488',
      whatsapp_number: tenant.whatsapp_number || '',
      phone: tenant.phone || '',
      email: tenant.email || '',
      city: tenant.city || 'Bogotá',
      address: tenant.address || '',
      schedule_summary: tenant.schedule_summary || '',
      specialties: tenant.specialties || '',
      nequi_phone: tenant.nequi_phone || '',
      nequi_account_holder: tenant.nequi_account_holder || '',
      nequi_account_type: tenant.nequi_account_type || 'Personal',
      bold_api_key: tenant.bold_api_key || '',
      bold_secret_key: tenant.bold_secret_key || '',
      whatsapp_driver: tenant.whatsapp_driver || 'meta',
      meta_phone_number_id: tenant.meta_phone_number_id || '',
      meta_waba_id: tenant.meta_waba_id || '',
      meta_verify_token: tenant.meta_verify_token || '',
      meta_access_token: tenant.meta_access_token || '',
      plan_name: tenant.plan_name || 'Pro Salon',
      subscription_status: tenant.subscription_status || 'active',
      max_appointments_per_month: tenant.max_appointments_per_month ?? 500,
      is_active: tenant.is_active ?? true
    };
    this.showBoldSecret.set(false);
    this.showMetaToken.set(false);
    this.showTenantModal.set(true);
  }

  saveTenant(): void {
    if (!this.tenantForm.name.trim()) {
      this.nuvexNotify.error('Campo requerido', 'El nombre comercial o razón social es obligatorio.');
      return;
    }

    this.isSavingTenant.set(true);

    if (this.editingTenant()) {
      this.superAdminService.updateTenant(this.editingTenant()!.id, this.tenantForm).subscribe({
        next: () => {
          this.isSavingTenant.set(false);
          this.showTenantModal.set(false);
          this.editingTenant.set(null);
          this.loadSuperAdminData();
          this.nuvexNotify.success('Salón actualizado', 'Los datos y configuraciones del salón han sido actualizados exitosamente.');
        },
        error: (err) => {
          this.isSavingTenant.set(false);
          this.nuvexNotify.error('Error', err?.error?.message || 'No fue posible actualizar el salón.');
        }
      });
      return;
    }

    this.superAdminService.createTenant(this.tenantForm).subscribe({
      next: () => {
        this.isSavingTenant.set(false);
        this.showTenantModal.set(false);
        this.editingTenant.set(null);
        this.loadSuperAdminData();
        this.nuvexNotify.success('Salón registrado', 'El nuevo salón inquilino ha sido configurado en Nuvex.');
      },
      error: (err) => {
        this.isSavingTenant.set(false);
        this.nuvexNotify.error('Error', err?.error?.message || 'No fue posible crear el salón.');
      }
    });
  }

  toggleTenantStatus(tenant: SuperTenant): void {
    this.superAdminService.updateTenant(tenant.id, { is_active: !tenant.is_active }).subscribe({
      next: () => this.loadSuperAdminData(),
      error: (err) => console.error('Error al alternar estado tenant:', err)
    });
  }

  openCreateUserModal(): void {
    this.editingUser.set(null);
    this.userForm = {
      name: '',
      email: '',
      password: '',
      role: 'ADMIN',
      tenant_id: this.superTenants().length > 0 ? this.superTenants()[0].id : null
    };
    this.showUserModal.set(true);
  }

  openEditUserModal(user: SuperUser): void {
    this.editingUser.set(user);
    this.userForm = {
      name: user.name,
      email: user.email,
      password: '',
      role: user.role,
      tenant_id: user.tenant_id ?? null
    };
    this.showUserModal.set(true);
  }

  closeUserModal(): void {
    this.showUserModal.set(false);
    this.editingUser.set(null);
  }

  saveSuperUser(): void {
    if (!this.userForm.name.trim() || !this.userForm.email.trim()) {
      this.nuvexNotify.warning('Campos incompletos', 'Nombre y correo electrónico son requeridos.');
      return;
    }

    const currentEditing = this.editingUser();

    if (currentEditing) {
      const payload: { name: string; email: string; role: string; tenant_id: number | null; password?: string } = {
        name: this.userForm.name.trim(),
        email: this.userForm.email.trim(),
        role: this.userForm.role,
        tenant_id: this.userForm.tenant_id
      };

      if (this.userForm.password.trim()) {
        if (this.userForm.password.trim().length < 8) {
          this.nuvexNotify.warning('Contraseña muy corta', 'La contraseña debe contener mínimo 8 caracteres.');
          return;
        }
        payload.password = this.userForm.password.trim();
      }

      this.superAdminService.updateUser(currentEditing.id, payload).subscribe({
        next: () => {
          this.closeUserModal();
          this.loadSuperAdminData();
          this.nuvexNotify.success('Usuario actualizado', 'Los datos del usuario han sido actualizados exitosamente.');
        },
        error: (err) => {
          this.nuvexNotify.error('Error al actualizar', err?.error?.message || 'No fue posible actualizar los datos del usuario.');
        }
      });
    } else {
      if (!this.userForm.password.trim()) {
        this.nuvexNotify.warning('Contraseña requerida', 'Por favor ingresa una contraseña temporal para el nuevo usuario.');
        return;
      }

      if (this.userForm.password.trim().length < 8) {
        this.nuvexNotify.warning('Contraseña muy corta', 'La contraseña debe contener mínimo 8 caracteres.');
        return;
      }

      this.superAdminService.createUser(this.userForm).subscribe({
        next: () => {
          this.closeUserModal();
          this.loadSuperAdminData();
          this.nuvexNotify.success('Usuario creado', 'El usuario ha sido registrado en la plataforma.');
        },
        error: (err) => {
          this.nuvexNotify.error('Error', err?.error?.message || 'No fue posible registrar al usuario.');
        }
      });
    }
  }

  async deleteSuperUser(id: number): Promise<void> {
    const ok = await this.nuvexNotify.confirm({
      title: '¿Eliminar usuario de la plataforma?',
      subtitle: 'El usuario perderá inmediatamente el acceso al sistema',
      variant: 'danger',
      icon: 'trash',
      confirmText: 'Sí, Eliminar Usuario',
      cancelText: 'Cancelar'
    });
    if (!ok) return;

    this.superAdminService.deleteUser(id).subscribe({
      next: () => {
        this.nuvexNotify.success('Usuario eliminado', 'El usuario ha sido retirado de la plataforma.');
        this.loadSuperAdminData();
      },
      error: (err) => {
        this.nuvexNotify.error('Error al eliminar', err?.error?.message || 'Error al eliminar usuario.');
      }
    });
  }

  formatCurrency(amount: number): string {
    return new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(amount);
  }

  getAppointmentStatusBadge(status: string): { label: string; class: string } {
    const s = (status || '').toLowerCase();
    switch (s) {
      case 'confirmed':
      case 'confirmada':
        return { label: 'Confirmada', class: 'bg-emerald-50 text-emerald-700 border border-emerald-200/80' };
      case 'completed':
      case 'completada':
        return { label: 'Completada', class: 'bg-blue-50 text-blue-700 border border-blue-200/80' };
      case 'pending':
      case 'pendiente':
        return { label: 'Pendiente', class: 'bg-amber-50 text-amber-700 border border-amber-200/80' };
      case 'cancelled':
      case 'cancelada':
        return { label: 'Cancelada', class: 'bg-rose-50 text-rose-700 border border-rose-200/80' };
      case 'no_show':
      case 'no asistió':
        return { label: 'No Asistió', class: 'bg-slate-100 text-slate-600 border border-slate-200/80' };
      default:
        return { label: status || 'Agendada', class: 'bg-purple-50 text-purple-700 border border-purple-200/80' };
    }
  }

  // =========================================================================
  // GESTIÓN DE HORARIOS Y AUTOMATIZACIONES DE RECORDATORIOS
  // =========================================================================

  loadReminderSettings(): void {
    this.superAdminService.getReminderSettings().subscribe({
      next: (res) => {
        this.reminderSettings.set(res);
        this.reminderTime.set(res.reminder_time || '10:00');
        this.isReminderEnabled.set(res.is_enabled);
        this.isMailNotificationsEnabled.set(!!res.mail_notifications_enabled);
      },
      error: (err) => console.error('Error al cargar configuración de recordatorios:', err)
    });

    this.loadReminderJobRuns(this.runsPage());
  }

  loadReminderJobRuns(page: number = 1): void {
    const safePage = Math.max(1, page);
    this.runsPage.set(safePage);
    this.isLoadingRuns.set(true);

    this.superAdminService.getReminderJobRuns(safePage, this.runsPerPage(), this.runsSourceFilter()).subscribe({
      next: (res) => {
        this.reminderJobRuns.set(res.data || []);
        this.runsMeta.set(res.meta || null);
        this.isLoadingRuns.set(false);
      },
      error: (err) => {
        console.error('Error al cargar historial de ejecuciones del job:', err);
        this.isLoadingRuns.set(false);
      }
    });
  }

  changeRunsPage(page: number): void {
    const meta = this.runsMeta();
    if (!meta || page < 1 || page > meta.last_page || page === meta.current_page) {
      return;
    }
    this.loadReminderJobRuns(page);
  }

  changeRunsPerPage(perPage: number | string): void {
    const parsed = Number(perPage) || 10;
    this.runsPerPage.set(parsed);
    this.loadReminderJobRuns(1);
  }

  changeRunsSourceFilter(source: string): void {
    this.runsSourceFilter.set(source);
    this.loadReminderJobRuns(1);
  }

  openRunNotificationsModal(run: ReminderJobRunItem): void {
    this.selectedReminderRun.set(run);
    this.runNotifications.set([]);
    this.runNotificationsMeta.set(null);
    this.runNotificationsPage.set(1);
    this.showRunNotificationsModal.set(true);
    this.loadRunNotifications(run.id, 1);
  }

  closeRunNotificationsModal(): void {
    this.showRunNotificationsModal.set(false);
    this.selectedReminderRun.set(null);
    this.runNotifications.set([]);
    this.runNotificationsMeta.set(null);
  }

  loadRunNotifications(runId: number, page: number = 1): void {
    const safePage = Math.max(1, page);
    this.runNotificationsPage.set(safePage);
    this.isLoadingRunNotifications.set(true);

    this.superAdminService.getReminderJobRunNotifications(runId, safePage, this.runNotificationsPerPage()).subscribe({
      next: (res) => {
        if (res.run) {
          this.selectedReminderRun.set(res.run);
        }
        this.runNotifications.set(res.data || []);
        this.runNotificationsMeta.set(res.meta || null);
        this.isLoadingRunNotifications.set(false);
      },
      error: (err) => {
        console.error('Error al cargar notificaciones de la ejecución:', err);
        this.isLoadingRunNotifications.set(false);
        this.nuvexNotify.error('Error al consultar notificaciones', err?.error?.message || 'No fue posible obtener el detalle de la ejecución.');
      }
    });
  }

  changeRunNotificationsPage(page: number): void {
    const run = this.selectedReminderRun();
    const meta = this.runNotificationsMeta();
    if (!run || !meta || page < 1 || page > meta.last_page || page === meta.current_page) {
      return;
    }
    this.loadRunNotifications(run.id, page);
  }

  readonly resendingLogId = signal<number | null>(null);

  resendReminderNotification(notif: ReminderJobRunNotificationItem): void {
    if (this.resendingLogId() !== null) {
      return;
    }

    this.resendingLogId.set(notif.id);
    this.superAdminService.resendReminderLog(notif.id).subscribe({
      next: (res) => {
        this.resendingLogId.set(null);
        this.nuvexNotify.success('Recordatorio reenviado', res.message || 'El mensaje fue despachado nuevamente por WhatsApp.');
        const run = this.selectedReminderRun();
        if (run) {
          this.loadRunNotifications(run.id, this.runNotificationsPage());
        }
      },
      error: (err) => {
        this.resendingLogId.set(null);
        this.nuvexNotify.error('No se pudo reenviar', err?.error?.message || 'Ocurrió un error al reintentar el envío por WhatsApp.');
        const run = this.selectedReminderRun();
        if (run) {
          this.loadRunNotifications(run.id, this.runNotificationsPage());
        }
      }
    });
  }

  changeRunNotificationsPerPage(perPage: number | string): void {
    const run = this.selectedReminderRun();
    const parsed = Number(perPage) || 10;
    this.runNotificationsPerPage.set(parsed);
    if (run) {
      this.loadRunNotifications(run.id, 1);
    }
  }

  getVisiblePages(meta: PaginationMeta | null): number[] {
    if (!meta || meta.last_page <= 1) {
      return meta ? [1] : [];
    }
    const maxButtons = 5;
    let start = Math.max(1, meta.current_page - Math.floor(maxButtons / 2));
    let end = Math.min(meta.last_page, start + maxButtons - 1);
    if (end - start + 1 < maxButtons) {
      start = Math.max(1, end - maxButtons + 1);
    }
    const pages: number[] = [];
    for (let i = start; i <= end; i++) {
      pages.push(i);
    }
    return pages;
  }

  formatDuration(durationMs: number | null | undefined): string {
    if (durationMs === null || durationMs === undefined) {
      return '—';
    }
    if (durationMs < 1000) {
      return `${durationMs} ms`;
    }
    const seconds = durationMs / 1000;
    if (seconds < 60) {
      return `${seconds.toFixed(1)} s`;
    }
    const mins = Math.floor(seconds / 60);
    const remSec = Math.round(seconds % 60);
    return `${mins}m ${remSec}s`;
  }

  getTriggerSourceLabel(source: string): string {
    switch ((source || '').toLowerCase()) {
      case 'cron':
        return 'Automático (Cron)';
      case 'manual':
        return 'Disparo Manual';
      case 'cli':
        return 'Consola Artisan';
      default:
        return source || 'Sistema';
    }
  }

  getTargetModeLabel(mode: string): string {
    switch ((mode || '').toLowerCase()) {
      case 'tomorrow':
        return 'Día siguiente (L–V)';
      case 'next-business-day':
        return 'Siguiente día hábil (Sáb)';
      case 'date':
        return 'Fecha específica';
      default:
        return 'Automático';
    }
  }

  setTimePreset(time: string): void {
    this.reminderTime.set(time);
  }

  saveReminderSettings(): void {
    const time = this.reminderTime();
    if (!time || !/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(time)) {
      this.nuvexNotify.warning('Formato inválido', 'Debes ingresar una hora en formato HH:mm (ej. 10:00 o 08:30).');
      return;
    }

    this.isSavingReminder.set(true);
    this.superAdminService.updateReminderSettings({
      reminder_time: time,
      is_enabled: this.isReminderEnabled(),
      mail_notifications_enabled: this.isMailNotificationsEnabled()
    }).subscribe({
      next: (res) => {
        this.isSavingReminder.set(false);
        this.nuvexNotify.success('Configuración Guardada', res.message || `Ajustes guardados exitosamente.`);
        this.loadReminderSettings();
      },
      error: (err) => {
        this.isSavingReminder.set(false);
        this.nuvexNotify.error('Error al guardar', err?.error?.message || 'No fue posible guardar la configuración.');
      }
    });
  }

  setManualDatePreset(type: 'tomorrow' | 'next_business_day'): void {
    if (type === 'tomorrow') {
      const tomorrow = new Date();
      tomorrow.setDate(tomorrow.getDate() + 1);
      this.manualDate.set(tomorrow.toISOString().split('T')[0]);
    } else if (type === 'next_business_day') {
      const bizDate = this.reminderSettings()?.next_business_day_info?.date;
      if (bizDate) {
        this.manualDate.set(bizDate);
      } else {
        const tomorrow = new Date();
        tomorrow.setDate(tomorrow.getDate() + 1);
        this.manualDate.set(tomorrow.toISOString().split('T')[0]);
      }
    }
  }

  triggerManualExecution(): void {
    const date = this.manualDate();
    if (!date) {
      this.nuvexNotify.warning('Fecha requerida', 'Por favor selecciona la fecha de las citas a procesar.');
      return;
    }

    this.isExecutingManual.set(true);
    this.manualOutput.set(null);

    this.superAdminService.triggerManualReminders({
      date,
      force: this.manualForce()
    }).subscribe({
      next: (res) => {
        this.isExecutingManual.set(false);
        this.manualOutput.set(res.output || 'Proceso finalizado correctamente.');
        this.nuvexNotify.success('Recordatorios Ejecutados', res.message || 'Ejecución manual completada con éxito.');
        this.runsPage.set(1);
        this.loadReminderSettings();
      },
      error: (err) => {
        this.isExecutingManual.set(false);
        this.manualOutput.set('Error: ' + (err?.error?.message || err.message));
        this.nuvexNotify.error('Error al ejecutar', err?.error?.message || 'Ocurrió un error en la ejecución.');
        this.runsPage.set(1);
        this.loadReminderJobRuns(1);
      }
    });
  }
}
