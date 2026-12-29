import { Component, OnInit, signal, computed, inject } from '@angular/core';
import { CommonModule } from '@angular/common';
import { RouterLink } from '@angular/router';
import { Title } from '@angular/platform-browser';
import { FormsModule, ReactiveFormsModule, FormBuilder, FormGroup, Validators } from '@angular/forms';
import { ApiService } from '../../core/services/api.service';
import { StorageService } from '../../core/services/storage.service';
import { NuvexNotificationService } from '../../core/services/nuvex-notification.service';
import { Service, AvailableSlot, AvailableDateItem, ClientProfile, ClientLoyaltySummary, AppointmentResponse, SalonProfile, PublicReview } from '../../core/models/booking.models';
import { environment } from '../../../environments/environment';

@Component({
  selector: 'app-booking',
  standalone: true,
  imports: [CommonModule, FormsModule, ReactiveFormsModule, RouterLink],
  templateUrl: './booking.component.html',
  styleUrls: ['./booking.component.css']
})
export class BookingComponent implements OnInit {
  private api = inject(ApiService);
  private storage = inject(StorageService);
  private fb = inject(FormBuilder);
  private nuvexNotify = inject(NuvexNotificationService);
  private titleService = inject(Title);

  // Stepper State: 1: Servicio, 2: Fecha, 3: Tus Datos, 4: Confirmación / Abono, 5: Reserva Confirmada
  currentStep = signal<number>(1);
  isLoading = signal<boolean>(false);
  isSubmitting = signal<boolean>(false);
  errorMessage = signal<string | null>(null);

  // Search & Filter
  searchQuery = signal<string>('');
  selectedCategory = signal<string>('ALL');

  // Salon / Tenant Branding (100% Dynamic)
  salonProfile = signal<SalonProfile | null>(null);

  // Services State
  services = signal<Service[]>([]);
  selectedService = signal<Service | null>(null);
  detailService = signal<Service | null>(null);

  // Public Client Reviews (Testimonios verificados)
  publicReviews = signal<PublicReview[]>([]);
  reviewsSummary = signal<{ average_rating: number; total_reviews: number }>({ average_rating: 0, total_reviews: 0 });
  readonly reviewStars = [1, 2, 3, 4, 5];

  // Service-specific Reviews Modal (paginación de 5 opiniones por página)
  serviceReviewsModalOpen = signal<boolean>(false);
  serviceReviewsTarget = signal<Service | null>(null);
  serviceReviewsList = signal<PublicReview[]>([]);
  serviceReviewsLoading = signal<boolean>(false);
  serviceReviewsPage = signal<number>(1);
  serviceReviewsLastPage = signal<number>(1);
  serviceReviewsTotal = signal<number>(0);
  serviceReviewsAverage = signal<number>(0);

  // Category Filter Tabs (NÍTIDO · Lavado de Cascos)
  categories = [
    { key: 'ALL', label: 'Todos' },
    { key: 'LAVADO_INTEGRAL', label: 'Lavado Integral' },
    { key: 'VAPOR_DESINFECCION', label: 'Desinfección a Vapor' },
    { key: 'COMBOS', label: 'Combos' },
    { key: 'EXPRESS', label: 'Express' },
    { key: 'ACCESORIOS', label: 'Visores y Accesorios' }
  ];

  // Days State (Disponibilidad por fecha y cupos diarios)
  private getInitialDays(): AvailableDateItem[] {
    const days: AvailableDateItem[] = [];
    const dayNames = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
    const monthNames = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
    const now = new Date();

    for (let i = 0; i < 30; i++) {
      const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + i);
      const isSunday = d.getDay() === 0;
      const year = d.getFullYear();
      const month = String(d.getMonth() + 1).padStart(2, '0');
      const dayNum = String(d.getDate()).padStart(2, '0');
      const dateStr = `${year}-${month}-${dayNum}`;

      days.push({
        date: dateStr,
        day_short: dayNames[d.getDay()],
        day_number: d.getDate(),
        month_short: monthNames[d.getMonth()],
        is_open: !isSunday,
        is_available: !isSunday,
        remaining_spots: null,
        max_daily_capacity: null,
        status_label: isSunday ? 'Cerrado' : 'Disponible'
      });
    }
    return days;
  }

  availableDays = signal<AvailableDateItem[]>(this.getInitialDays());
  selectedDate = signal<string>(this.getInitialDays().find(d => d.is_available)?.date || '');
  availableSlots = signal<AvailableSlot[]>([]);
  selectedSlot = signal<AvailableSlot | null>(null);
  loadingSlots = signal<boolean>(false);
  loadingDates = signal<boolean>(false);

  selectedDateInfo = computed<AvailableDateItem | null>(() => {
    const chosen = this.selectedDate();
    if (!chosen) return null;
    return this.availableDays().find(d => d.date === chosen) || null;
  });

  minDate = computed(() => {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  });

  maxDate = computed(() => {
    const now = new Date();
    const future = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 60);
    const y = future.getFullYear();
    const m = String(future.getMonth() + 1).padStart(2, '0');
    const d = String(future.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  });

  // Step Completion Guards (solo fecha disponible, sin requerir horario)
  isStep2Valid = computed(() => {
    const info = this.selectedDateInfo();
    return !!(this.selectedService() && this.selectedDate() && info && info.is_available);
  });
  isStep3Valid = signal<boolean>(false);

  // Client Profile & Payment State
  clientForm!: FormGroup;
  private lastLookedUpPhone = '';
  showPrivacyModal = signal<boolean>(false);
  isExistingClient = signal<boolean>(false);
  isRecurringClient = signal<boolean>(false);
  existingClientName = signal<string>('');
  clientLoyalty = signal<ClientLoyaltySummary | null>(null);
  useLoyaltyReward = signal<boolean>(false);
  isCheckingClient = signal<boolean>(false);
  copiedNequi = signal<boolean>(false);
  paymentMethod = signal<'NEQUI' | 'BOLD'>('NEQUI');
  isBoldEnabled = computed(() => {
    return !!this.salonProfile()?.is_bold_enabled;
  });

  canRedeemLoyaltyReward = computed(() => {
    const loyalty = this.clientLoyalty();
    const svc = this.selectedService();
    if (!loyalty || loyalty.available_rewards < 1 || !svc) {
      return false;
    }
    const stamps = svc.loyalty_stamps !== undefined && svc.loyalty_stamps !== null ? Number(svc.loyalty_stamps) : 1;
    return stamps === 1;
  });

  isLoyaltyRewardActive = computed(() => {
    return this.useLoyaltyReward() && this.canRedeemLoyaltyReward();
  });

  toggleLoyaltyReward(): void {
    if (!this.canRedeemLoyaltyReward()) {
      this.useLoyaltyReward.set(false);
      return;
    }
    this.useLoyaltyReward.update(v => !v);
  }

  isDepositRequired = computed(() => {
    if (this.isLoyaltyRewardActive()) {
      return false;
    }
    const profile = this.salonProfile();
    if (profile && profile.require_deposit === false) {
      return false;
    }
    if (this.isRecurringClient()) {
      return false;
    }
    const svc = this.selectedService();
    if (!svc) return false;
    const deposit = Number(svc.deposit_amount || 0);
    return deposit > 0;
  });

  selectPaymentMethod(method: 'NEQUI' | 'BOLD'): void {
    if (method === 'BOLD' && !this.isBoldEnabled()) {
      return;
    }
    this.paymentMethod.set(method);
  }
  receiptFile: File | null = null;
  receiptPreview = signal<string | null>(null);
  nequiInfo = signal<{ account_number: string; account_holder: string; instructions: string }>({
    account_number: '',
    account_holder: '',
    instructions: 'Transfiere el anticipo a este número de Nequi y adjunta el comprobante.'
  });

  // Result & Mobile Summary
  bookingResult = signal<AppointmentResponse['data'] | null>(null);
  summaryVisible = signal<boolean>(false);

  // Lookup Modal State
  showLookupModal = signal<boolean>(false);
  lookupQuery = signal<string>('');
  isLookingUp = signal<boolean>(false);
  lookupResult = signal<any | null>(null);
  lookupResults = signal<any[]>([]);
  selectedLookupIndex = signal<number>(0);
  lookupViewMode = signal<'list' | 'detail'>('detail');
  lookupError = signal<string | null>(null);
  isConfirmingAttendance = signal<boolean>(false);
  attendanceConfirmedSuccess = signal<string | null>(null);

  toggleSummary(): void {
    this.summaryVisible.update(v => !v);
  }

  // Computed: Filtered Services
  filteredServices = computed(() => {
    let list = this.services();
    const cat = this.selectedCategory();
    const q = this.searchQuery().toLowerCase().trim();

    if (cat !== 'ALL') {
      list = list.filter(s => {
        const c = (s.category || '').toUpperCase();
        return c.includes(cat) || (s.name || '').toUpperCase().includes(cat);
      });
    }

    if (q) {
      list = list.filter(s => s.name.toLowerCase().includes(q) || (s.description || '').toLowerCase().includes(q));
    }

    return list.slice().sort((a, b) => {
      const favA = (a.is_favorite || a.featured) ? 1 : 0;
      const favB = (b.is_favorite || b.featured) ? 1 : 0;
      return favB - favA;
    });
  });

  formattedDateDisplay = computed(() => {
    const dateStr = this.selectedDate();
    if (!dateStr) return '';
    try {
      const [year, month, day] = dateStr.split('-').map(Number);
      const date = new Date(year, month - 1, day);
      return new Intl.DateTimeFormat('es-CO', { 
        weekday: 'long', 
        day: 'numeric', 
        month: 'long',
        year: 'numeric'
      }).format(date);
    } catch {
      return dateStr;
    }
  });

  getCategoryLabel(key: string): string {
    const cat = this.categories.find(c => c.key === key);
    return cat ? cat.label : key;
  }

  formatPrice(amount?: number | string | null): string {
    const num = Number(amount || 0);
    return new Intl.NumberFormat('es-CO').format(num);
  }

  formatTime12h(timeStr?: string): string {
    if (!timeStr) return '';
    const parts = timeStr.split(':');
    if (parts.length < 2) return timeStr;
    const h = parseInt(parts[0], 10);
    const m = parseInt(parts[1], 10);
    if (isNaN(h) || isNaN(m)) return timeStr;
    const period = h >= 12 ? 'PM' : 'AM';
    const h12 = h % 12 || 12;
    return `${String(h12).padStart(2, '0')}:${String(m).padStart(2, '0')} ${period}`;
  }

  private isTenantWorkingDay(dayOfWeek: number): boolean {
    const workingDays = this.salonProfile()?.working_days;
    if (Array.isArray(workingDays) && workingDays.length > 0) {
      return workingDays.includes(dayOfWeek);
    }
    return dayOfWeek !== 0;
  }

  generateUpcomingDays(): void {
    const days: AvailableDateItem[] = [];
    const dayNames = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
    const monthNames = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
    const now = new Date();

    for (let i = 0; i < 30; i++) {
      const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + i);
      const isOpen = this.isTenantWorkingDay(d.getDay());
      const year = d.getFullYear();
      const month = String(d.getMonth() + 1).padStart(2, '0');
      const dayNum = String(d.getDate()).padStart(2, '0');
      const dateStr = `${year}-${month}-${dayNum}`;

      days.push({
        date: dateStr,
        day_short: dayNames[d.getDay()],
        day_number: d.getDate(),
        month_short: monthNames[d.getMonth()],
        is_open: isOpen,
        is_available: isOpen,
        remaining_spots: null,
        max_daily_capacity: null,
        status_label: isOpen ? 'Disponible' : 'Cerrado'
      });
    }
    this.availableDays.set(days);

    const isCurrentDateValid = this.selectedDate() && days.some(d => d.date === this.selectedDate() && d.is_available);
    if (!isCurrentDateValid) {
      const firstOpen = days.find(d => d.is_available);
      if (firstOpen) {
        this.selectedDate.set(firstOpen.date);
      }
    }
  }

  selectDate(dateStr: string): void {
    const info = this.availableDays().find(d => d.date === dateStr);
    if (info && !info.is_available) {
      this.nuvexNotify.warning('Fecha sin cupo', 'Esta fecha no tiene cupos disponibles. Por favor elige otro día.');
      return;
    }
    this.selectedDate.set(dateStr);
    this.selectedSlot.set(null);
  }

  ngOnInit(): void {
    this.initForm();
    this.generateUpcomingDays();
    this.loadSalonProfile();
    this.loadServices();
    this.loadNequiInfo();
    this.loadPublicReviews();
  }

  loadPublicReviews(): void {
    this.api.getPublicReviews(6).subscribe(data => {
      if (data) {
        this.reviewsSummary.set(data.summary);
        this.publicReviews.set(data.reviews || []);
      }
    });
  }

  openServiceReviewsModal(event: Event, service: Service): void {
    event.stopPropagation();
    this.serviceReviewsTarget.set(service);
    this.serviceReviewsAverage.set(Number(service.average_rating || 0));
    this.serviceReviewsTotal.set(Number(service.reviews_count || 0));
    this.serviceReviewsPage.set(1);
    this.serviceReviewsLastPage.set(1);
    this.serviceReviewsList.set([]);
    this.serviceReviewsModalOpen.set(true);
    this.loadServiceReviewsPage(service.id, 1);
  }

  closeServiceReviewsModal(): void {
    this.serviceReviewsModalOpen.set(false);
  }

  loadServiceReviewsPage(serviceId: number, page: number): void {
    this.serviceReviewsLoading.set(true);
    this.api.getServiceReviewsPaginated(serviceId, page, 5).subscribe({
      next: (data) => {
        this.serviceReviewsLoading.set(false);
        this.serviceReviewsList.set(data?.reviews || []);
        this.serviceReviewsAverage.set(data?.summary?.average_rating ?? 0);
        this.serviceReviewsTotal.set(data?.summary?.total_reviews ?? 0);
        this.serviceReviewsPage.set(data?.meta?.current_page ?? page);
        this.serviceReviewsLastPage.set(data?.meta?.last_page ?? 1);
      },
      error: () => {
        this.serviceReviewsLoading.set(false);
      }
    });
  }

  goToServiceReviewsPage(page: number): void {
    const target = this.serviceReviewsTarget();
    if (!target || page < 1 || page > this.serviceReviewsLastPage() || this.serviceReviewsLoading()) {
      return;
    }
    this.loadServiceReviewsPage(target.id, page);
  }

  bookFromReviewsModal(): void {
    const target = this.serviceReviewsTarget();
    this.closeServiceReviewsModal();
    if (target) {
      this.selectService(target);
    }
  }

  loadSalonProfile(): void {
    this.api.getSalonProfile().subscribe(profile => {
      if (profile) {
        this.salonProfile.set(profile);
        const brandName = profile.display_name || profile.name || 'NÍTIDO';
        this.titleService.setTitle(`${brandName} · Lavado y Desinfección de Cascos`);
        if (typeof document !== 'undefined' && profile.primary_color) {
          document.documentElement.style.setProperty('--tenant-primary', profile.primary_color);
        }
        this.generateUpcomingDays();
      }
    });
  }

  private initForm(): void {
    this.clientForm = this.fb.group({
      phone: ['', [Validators.required, Validators.minLength(10)]],
      name: ['', [Validators.required, Validators.minLength(3)]],
      email: ['', [Validators.email]],
      notes: [''],
      accept_terms: [false, [Validators.requiredTrue]]
    });

    // Validar paso 3 al cambiar cualquier campo
    this.clientForm.valueChanges.subscribe(() => {
      this.isStep3Valid.set(this.checkStep3Validity());
    });

    // Escuchar únicamente cambios directos en el campo de teléfono
    this.clientForm.get('phone')?.valueChanges.subscribe(rawVal => {
      const clean = (rawVal || '').toString().replace(/\D/g, '');
      if (clean.length === 10) {
        if (clean !== this.lastLookedUpPhone) {
          this.lookupClientData(clean);
        }
      } else if (clean.length < 10) {
        this.lastLookedUpPhone = '';
        if (this.isExistingClient()) {
          this.isExistingClient.set(false);
          this.isRecurringClient.set(false);
          this.existingClientName.set('');
        }
        this.clientLoyalty.set(null);
        this.useLoyaltyReward.set(false);
      }
    });
  }

  checkStep3Validity(): boolean {
    const val = this.clientForm?.value;
    if (!val) return false;
    const phoneClean = (val.phone || '').toString().replace(/\D/g, '');
    const phoneValid = phoneClean.length === 10;
    const nameValid = !!(val.name && val.name.trim().length >= 3);
    const termsAccepted = !!val.accept_terms;
    return phoneValid && nameValid && termsAccepted;
  }

  openPrivacyModal(): void {
    this.showPrivacyModal.set(true);
  }

  closePrivacyModal(): void {
    this.showPrivacyModal.set(false);
  }

  acceptPrivacyPolicy(): void {
    this.clientForm.get('accept_terms')?.setValue(true);
    this.isStep3Valid.set(this.checkStep3Validity());
    this.closePrivacyModal();
  }

  loadServices(): void {
    this.isLoading.set(true);
    this.api.getServices().subscribe({
      next: (data: Service[]) => {
        this.services.set(data);
        this.isLoading.set(false);
      },
      error: () => this.isLoading.set(false)
    });
  }

  loadNequiInfo(): void {
    this.api.getNequiInfo().subscribe(info => {
      this.nequiInfo.set(info);
    });
  }

  loadSavedDeviceProfile(): void {
    const profile = this.storage.getSavedProfile();
    if (profile && profile.phone) {
      const cleanPhone = profile.phone.replace(/\D/g, '');
      this.clientForm.patchValue({
        phone: cleanPhone,
        name: profile.name || '',
        email: profile.email || '',
        notes: profile.notes || ''
      }, { emitEvent: true });
      this.isStep3Valid.set(this.checkStep3Validity());
      if (cleanPhone.length === 10) {
        this.lookupClientData(cleanPhone);
      }
    }
  }

  lookupClientData(phone: string): void {
    const clean = phone.replace(/\D/g, '');
    if (clean.length < 10) {
      this.isExistingClient.set(false);
      this.isRecurringClient.set(false);
      this.existingClientName.set('');
      this.clientLoyalty.set(null);
      this.useLoyaltyReward.set(false);
      this.lastLookedUpPhone = '';
      return;
    }

    if (clean === this.lastLookedUpPhone && (this.isExistingClient() || this.isCheckingClient())) {
      return;
    }

    this.lastLookedUpPhone = clean;
    this.isCheckingClient.set(true);
    this.api.lookupClient(clean).subscribe({
      next: (profile: ClientProfile | null) => {
        this.isCheckingClient.set(false);
        if (profile && profile.name) {
          this.isExistingClient.set(true);
          const recurring = profile.is_recurring === true || profile.is_new === false || profile.is_legacy === true || profile.is_registered === true;
          this.isRecurringClient.set(recurring);
          this.existingClientName.set(profile.name);
          this.clientLoyalty.set(profile.loyalty ?? null);
          this.useLoyaltyReward.set(false);
          this.clientForm.patchValue({
            name: profile.name,
            email: profile.email || this.clientForm.get('email')?.value || ''
          }, { emitEvent: false });
          this.isStep3Valid.set(this.checkStep3Validity());
        } else {
          this.isExistingClient.set(false);
          this.isRecurringClient.set(false);
          this.existingClientName.set('');
          this.clientLoyalty.set(null);
          this.useLoyaltyReward.set(false);
        }
      },
      error: () => {
        this.isCheckingClient.set(false);
        this.isExistingClient.set(false);
        this.isRecurringClient.set(false);
        this.existingClientName.set('');
      }
    });
  }

  selectService(svc: Service): void {
    this.selectedService.set(svc);
    this.selectedSlot.set(null);
    this.currentStep.set(2);
    this.loadAvailableDatesForService(svc.id);
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  loadAvailableDatesForService(serviceId: number): void {
    this.loadingDates.set(true);
    this.api.getAvailableDates(serviceId, 30).subscribe({
      next: (dates: AvailableDateItem[]) => {
        if (dates && dates.length > 0) {
          this.availableDays.set(dates);
          const isCurrentValid = this.selectedDate() && dates.some(d => d.date === this.selectedDate() && d.is_available);
          if (!isCurrentValid) {
            const firstAvailable = dates.find(d => d.is_available);
            this.selectedDate.set(firstAvailable ? firstAvailable.date : '');
          }
        }
        this.loadingDates.set(false);
      },
      error: () => {
        this.loadingDates.set(false);
      }
    });
  }

  openServiceDetail(svc: Service, event?: MouseEvent): void {
    if (event) {
      event.stopPropagation();
    }
    this.detailService.set(svc);
  }

  closeServiceDetail(): void {
    this.detailService.set(null);
  }

  confirmServiceFromDetail(svc: Service): void {
    this.selectService(svc);
    this.closeServiceDetail();
  }

  openCalendarPicker(input: HTMLInputElement): void {
    if (!input) return;
    try {
      if (typeof input.showPicker === 'function') {
        input.showPicker();
      } else {
        input.focus();
        input.click();
      }
    } catch (e) {
      input.focus();
      input.click();
    }
  }

  scrollDays(direction: 'left' | 'right'): void {
    const container = document.getElementById('days-carousel-container');
    if (container) {
      const scrollAmount = 280;
      container.scrollBy({
        left: direction === 'left' ? -scrollAmount : scrollAmount,
        behavior: 'smooth'
      });
    }
  }

  private isSameDayCutoffPassed(dateStr: string): boolean {
    const now = new Date();
    const todayStr = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
    return dateStr === todayStr && now.getHours() >= 17;
  }

  onDateChange(event: Event): void {
    const input = event.target as HTMLInputElement;
    if (!input || !input.value) return;
    const chosenDate = input.value;

    if (this.isSameDayCutoffPassed(chosenDate)) {
      this.nuvexNotify.warning(
        'Horario de cierre para hoy',
        'Las recogidas para el mismo día solo se pueden agendar antes de las 5:00 PM. Por favor elige una fecha a partir de mañana.'
      );
      return;
    }

    const existing = this.availableDays().find(d => d.date === chosenDate);
    if (existing) {
      if (!existing.is_available) {
        this.nuvexNotify.warning('Fecha sin cupo', existing.is_open
          ? 'Los cupos para esta fecha ya están completos. Por favor elige otro día.'
          : 'Esta fecha no está habilitada para atención. Por favor elige otro día.');
        return;
      }
    } else {
      const parts = chosenDate.split('-');
      if (parts.length === 3) {
        const d = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
        const dayNames = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
        const monthNames = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];
        const isOpen = this.isTenantWorkingDay(d.getDay());
        if (!isOpen) {
          this.nuvexNotify.warning('Día cerrado', 'Esta fecha no está habilitada para atención. Por favor elige otro día.');
          return;
        }
        const newDay: AvailableDateItem = {
          date: chosenDate,
          day_short: dayNames[d.getDay()],
          day_number: d.getDate(),
          month_short: monthNames[d.getMonth()],
          is_open: isOpen,
          is_available: isOpen,
          remaining_spots: null,
          max_daily_capacity: null,
          status_label: 'Disponible'
        };
        const updated = [...this.availableDays(), newDay].sort((a, b) => a.date.localeCompare(b.date));
        this.availableDays.set(updated);
      }
    }

    this.selectedDate.set(chosenDate);
    this.selectedSlot.set(null);

    setTimeout(() => {
      const el = document.getElementById('day-pill-' + chosenDate);
      if (el) {
        el.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
      }
    }, 100);
  }

  loadSlotsForCurrentSelection(): void {
    const svc = this.selectedService();
    const date = this.selectedDate();
    if (!svc || !date) return;

    this.loadingSlots.set(true);
    this.availableSlots.set([]);
    this.selectedSlot.set(null);

    this.api.getAvailableSlots(svc.id, date).subscribe({
      next: (slots: AvailableSlot[]) => {
        if (slots && slots.length > 0) {
          this.availableSlots.set(slots);
          this.selectedSlot.set(slots[0]);
        } else {
          this.availableSlots.set([]);
          this.selectedSlot.set(null);
        }
        this.loadingSlots.set(false);
      },
      error: () => {
        this.loadingSlots.set(false);
        this.availableSlots.set([]);
      }
    });
  }

  selectSlot(slot: AvailableSlot): void {
    this.selectedSlot.set(slot);
  }

  formatPhoneInput(event: Event): void {
    const input = event.target as HTMLInputElement;
    const clean = input.value.replace(/\D/g, '').substring(0, 10);
    this.clientForm.get('phone')?.setValue(clean, { emitEvent: true });
    this.isStep3Valid.set(this.checkStep3Validity());
  }

  formatPhone(phone: string): string {
    const clean = phone.replace(/\D/g, '');
    if (clean.length <= 3) return clean;
    if (clean.length <= 6) return `${clean.substring(0, 3)} ${clean.substring(3)}`;
    return `${clean.substring(0, 3)} ${clean.substring(3, 6)} ${clean.substring(6, 10)}`;
  }

  copyNequiNumber(): void {
    const num = this.nequiInfo().account_number.replace(/\s/g, '');
    navigator.clipboard.writeText(num).then(() => {
      this.copiedNequi.set(true);
      setTimeout(() => this.copiedNequi.set(false), 2500);
    });
  }

  onReceiptSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    if (input.files && input.files[0]) {
      const file = input.files[0];
      if (file.size > 10 * 1024 * 1024) {
        this.nuvexNotify.error('Archivo demasiado pesado', 'El comprobante no debe superar 10 MB.');
        return;
      }
      this.receiptFile = file;
      const reader = new FileReader();
      reader.onload = () => {
        this.receiptPreview.set(reader.result as string);
      };
      reader.readAsDataURL(file);
    }
  }

  removeReceipt(): void {
    this.receiptFile = null;
    this.receiptPreview.set(null);
  }

  canProceedToStep4(): boolean {
    return this.isStep3Valid();
  }

  canGoToStep(targetStep: number): boolean {
    if (targetStep === 1) return true;
    if (targetStep === 2) return !!this.selectedService();
    if (targetStep === 3) return this.isStep2Valid();
    if (targetStep === 4) return this.isStep2Valid() && this.isStep3Valid();
    if (targetStep === 5) return !!this.bookingResult();
    return false;
  }

  goToStep(step: number): void {
    // Permite regresar a pasos anteriores completados
    if (step < this.currentStep()) {
      this.currentStep.set(step);
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }

    // No permite saltarse pasos hacia adelante
    if (step > this.currentStep() + 1) {
      return;
    }

    // Validaciones estrictas por paso
    if (this.currentStep() === 1 && !this.selectedService()) {
      this.nuvexNotify.warning('Tratamiento Requerido', 'Por favor selecciona un tratamiento del catálogo para continuar.');
      return;
    }

    if (this.currentStep() === 2 && !this.isStep2Valid()) {
      this.nuvexNotify.warning('Horario Requerido', 'Por favor selecciona una fecha con un turno disponible antes de avanzar.');
      return;
    }

    if (this.currentStep() === 3 && !this.isStep3Valid()) {
      this.clientForm.markAllAsTouched();
      if (!this.clientForm.get('accept_terms')?.value) {
        this.nuvexNotify.warning('Términos y Condiciones', 'Debes aceptar la política de tratamiento de datos personales para continuar.');
      } else {
        this.nuvexNotify.warning('Datos Incompletos', 'Por favor completa tu Nombre (mínimo 3 caracteres) y tu WhatsApp (10 dígitos) para continuar.');
      }
      return;
    }

    if (step === 4 && this.isStep3Valid()) {
      const formVal = this.clientForm.value;
      this.storage.saveProfile({
        name: formVal.name,
        phone: formVal.phone,
        email: formVal.email
      });
    }

    this.currentStep.set(step);
    window.scrollTo({ top: 0, behavior: 'smooth' });

    if (step === 2 && (!this.availableSlots().length || !this.selectedSlot())) {
      this.loadSlotsForCurrentSelection();
    }
  }

  confirmRecurringBooking(): void {
    this.submitBooking();
  }

  submitBooking(): void {
    if (!this.selectedService()) {
      this.nuvexNotify.warning('Tratamiento Requerido', 'Por favor selecciona un tratamiento.');
      this.goToStep(1);
      return;
    }

    if (!this.isStep2Valid()) {
      this.nuvexNotify.warning('Horario Requerido', 'Por favor selecciona una fecha y horario disponible.');
      this.goToStep(2);
      return;
    }

    if (!this.isStep3Valid()) {
      this.clientForm.markAllAsTouched();
      this.nuvexNotify.warning('Datos Incompletos', 'Por favor completa tu Nombre y celular WhatsApp.');
      this.goToStep(3);
      return;
    }

    // Solo exigir comprobante y validar método si el servicio requiere abono
    if (this.isDepositRequired()) {
      if (this.paymentMethod() === 'NEQUI' && !this.receiptFile) {
        this.nuvexNotify.warning('Comprobante Requerido', 'Por favor adjunta el comprobante de transferencia Nequi para apartar tu cupo.');
        return;
      }

      if (this.paymentMethod() === 'BOLD' && !this.isBoldEnabled()) {
        this.nuvexNotify.warning('Pasarela no disponible', 'La pasarela de pago en línea (Bold) no está habilitada para este salón.');
        this.paymentMethod.set('NEQUI');
        return;
      }
    }

    const svc = this.selectedService()!;
    const date = this.selectedDate();
    const formVal = this.clientForm.value;

    this.isSubmitting.set(true);
    this.errorMessage.set(null);

    const paymentMethodToSend = this.isDepositRequired() ? this.paymentMethod() : 'CASH';

    this.api.createBooking({
      service_id: svc.id,
      booking_date: date,
      start_time: undefined,
      client_name: (formVal.name || '').trim(),
      client_phone: (formVal.phone || '').replace(/\D/g, ''),
      client_email: formVal.email ? formVal.email.trim() : undefined,
      client_notes: formVal.notes ? formVal.notes.trim() : '',
      payment_method: paymentMethodToSend,
      receipt_file: this.isDepositRequired() ? (this.receiptFile || undefined) : undefined,
      use_loyalty_reward: this.isLoyaltyRewardActive()
    }).subscribe({
      next: (res: AppointmentResponse) => {
        this.isSubmitting.set(false);
        if (res && res.data) {
          this.bookingResult.set(res.data);
          this.currentStep.set(5);
          this.storage.saveProfile({
            name: (formVal.name || '').trim(),
            phone: (formVal.phone || '').replace(/\D/g, ''),
            email: formVal.email ? formVal.email.trim() : '',
            notes: formVal.notes ? formVal.notes.trim() : ''
          });
          window.scrollTo({ top: 0, behavior: 'smooth' });
        } else {
          this.errorMessage.set(res?.message || 'Ocurrió un error al procesar tu reserva.');
        }
      },
      error: (err: any) => {
        this.isSubmitting.set(false);
        let msg = 'Error al procesar la reserva. Verifica los datos e intenta de nuevo.';
        if (err.error) {
          if (err.error.message) msg = err.error.message;
          if (err.error.errors && typeof err.error.errors === 'object') {
            const errorDetails = Object.values(err.error.errors).flat().join(' ');
            if (errorDetails) msg += ` (${errorDetails})`;
          }
        }
        this.errorMessage.set(msg);
      }
    });
  }

  private resolveSalonWhatsAppPhone(): string {
    const raw = this.salonProfile()?.whatsapp_number || this.salonProfile()?.phone || '';
    const clean = raw.replace(/\D/g, '');
    if (clean.length === 10 && clean.startsWith('3')) {
      return `57${clean}`;
    }
    return clean;
  }

  getWhatsAppShareUrl(): string {
    const res = this.bookingResult() as any;
    if (!res) return '';
    const phone = this.resolveSalonWhatsAppPhone();
    if (!phone) return '';
    const dateVal = res.booking_date || res.date || '';
    const msg = `Hola NÍTIDO, acabo de reservar ${res.service_name} (#${res.appointment_number}) para el día ${dateVal}. Mi nombre es ${res.client_name}. ¿A qué hora coordinamos la recogida de mi casco?`;
    return `https://wa.me/${phone}?text=${encodeURIComponent(msg)}`;
  }

  getGeneralWhatsAppUrl(): string {
    if (this.salonProfile()?.whatsapp_url) {
      return this.salonProfile()!.whatsapp_url!;
    }
    const phone = this.resolveSalonWhatsAppPhone();
    if (!phone) return '';
    const salonName = this.salonProfile()?.display_name || this.salonProfile()?.name || 'el equipo';
    const msg = `Hola ${salonName}, quisiera consultar sobre tus servicios.`;
    return `https://wa.me/${phone}?text=${encodeURIComponent(msg)}`;
  }

  resetBooking(): void {
    this.bookingResult.set(null);
    this.receiptFile = null;
    this.receiptPreview.set(null);
    this.selectedService.set(null);
    this.selectedSlot.set(null);
    this.currentStep.set(1);
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  getServiceImage(svc: Service): string {
    if (svc.image_url) {
      if (svc.image_url.startsWith('http://') || svc.image_url.startsWith('https://')) {
        return svc.image_url;
      }
      if (svc.image_url.startsWith('/assets/') || svc.image_url.startsWith('assets/')) {
        return svc.image_url.startsWith('/') ? svc.image_url : `/${svc.image_url}`;
      }
      const cleanPath = svc.image_url.replace(/^\/?(storage\/)?/, '');
      const backendOrigin = environment.apiUrl.replace(/\/api\/v1\/?$/, '');
      return `${backendOrigin}/storage/${cleanPath}`;
    }

    const c = (svc.category || '').toUpperCase();
    if (c.includes('VAPOR') || c.includes('EXPRESS') || c.includes('DESINFEC')) {
      return '/assets/services/desinfeccion-vapor.jpg';
    }
    if (c.includes('COMBO') || c.includes('PAQUETE')) {
      return '/assets/services/combo-2-cascos.jpg';
    }
    return '/assets/services/lavado-integral.jpg';
  }

  onServiceImageError(event: Event, svc: Service): void {
    const img = event.target as HTMLImageElement;
    if (!img) return;

    if (img.dataset['hasFailed']) {
      img.style.display = 'none';
      return;
    }

    img.dataset['hasFailed'] = 'true';
    const c = (svc.category || '').toUpperCase();
    if (c.includes('VAPOR') || c.includes('EXPRESS')) {
      img.src = '/assets/services/desinfeccion-vapor.jpg';
    } else if (c.includes('COMBO')) {
      img.src = '/assets/services/combo-2-cascos.jpg';
    } else {
      img.src = '/assets/services/lavado-integral.jpg';
    }
  }

  openLookupModal(): void {
    this.showLookupModal.set(true);
    this.lookupError.set(null);
    this.attendanceConfirmedSuccess.set(null);
  }

  closeLookupModal(): void {
    this.showLookupModal.set(false);
    this.lookupError.set(null);
    this.attendanceConfirmedSuccess.set(null);
  }

  onLookupQueryChange(e: Event): void {
    const input = e.target as HTMLInputElement;
    this.lookupQuery.set(input?.value || '');
  }

  performLookup(): void {
    const q = this.lookupQuery().trim();
    if (!q) {
      this.lookupError.set('Por favor ingresa tu número de cita (ej: PA-2610...) o tu celular.');
      return;
    }

    this.isLookingUp.set(true);
    this.lookupError.set(null);
    this.lookupResult.set(null);
    this.lookupResults.set([]);
    this.attendanceConfirmedSuccess.set(null);

    this.api.checkAppointmentStatus(q).subscribe({
      next: (res: any) => {
        this.isLookingUp.set(false);
        const rawList = res?.appointments && Array.isArray(res.appointments) && res.appointments.length > 0
          ? res.appointments
          : (res?.data ? [res.data] : []);
        const list = rawList.slice(0, 3);

        if (list.length === 1) {
          this.lookupResults.set(list);
          this.selectedLookupIndex.set(0);
          this.lookupResult.set(list[0]);
          this.lookupViewMode.set('detail');
        } else if (list.length > 1) {
          this.lookupResults.set(list);
          this.selectedLookupIndex.set(0);
          this.lookupResult.set(null);
          this.lookupViewMode.set('list');
        } else {
          this.lookupResults.set([]);
          this.lookupResult.set(null);
          this.lookupViewMode.set('detail');
          this.lookupError.set(res?.message || 'No se encontró ninguna cita con los datos ingresados.');
        }
      },
      error: (err: any) => {
        this.isLookingUp.set(false);
        this.lookupResults.set([]);
        this.lookupResult.set(null);
        this.lookupViewMode.set('detail');
        const msg = err?.error?.message || 'No encontramos ninguna cita con el código o número de celular ingresado.';
        this.lookupError.set(msg);
      }
    });
  }

  viewAppointmentDetail(apt: any): void {
    this.lookupResult.set(apt);
    this.lookupViewMode.set('detail');
    this.attendanceConfirmedSuccess.set(null);
    this.lookupError.set(null);
  }

  backToAppointmentList(): void {
    this.lookupViewMode.set('list');
    this.lookupResult.set(null);
    this.attendanceConfirmedSuccess.set(null);
    this.lookupError.set(null);
  }

  selectLookupAppointment(index: number): void {
    this.selectedLookupIndex.set(index);
    const list = this.lookupResults();
    if (list[index]) {
      this.lookupResult.set(list[index]);
      this.lookupViewMode.set('detail');
      this.attendanceConfirmedSuccess.set(null);
      this.lookupError.set(null);
    }
  }

  confirmAttendanceInModal(): void {
    const apt = this.lookupResult();
    if (!apt || !apt.appointment_number) return;

    this.isConfirmingAttendance.set(true);
    const token = (apt as any).confirmation_token;
    const cleanPhone = (this.lookupQuery() || '').replace(/\D/g, '') || undefined;

    this.api.confirmAttendance(apt.appointment_number, token, cleanPhone).subscribe({
      next: (res: any) => {
        this.isConfirmingAttendance.set(false);
        if (res && res.success) {
          const nowIso = new Date().toISOString();
          this.attendanceConfirmedSuccess.set(res.message || '¡Asistencia confirmada exitosamente! Te esperamos.');
          this.lookupResult.update(cur => cur ? {
            ...cur,
            attendance_confirmed_at: nowIso,
            status: res.data?.status || cur.status,
            status_label: res.data?.status_label || cur.status_label
          } : cur);

          const targetNumber = apt.appointment_number;
          this.lookupResults.update(list => {
            return list.map(item => {
              if (item.appointment_number === targetNumber) {
                return {
                  ...item,
                  attendance_confirmed_at: nowIso,
                  status: res.data?.status || item.status,
                  status_label: res.data?.status_label || item.status_label
                };
              }
              return item;
            });
          });
        }
      },
      error: (err: any) => {
        this.isConfirmingAttendance.set(false);
        this.lookupError.set(err?.error?.message || 'No fue posible confirmar la asistencia en este momento.');
      }
    });
  }

  getLookupWhatsAppUrl(res: any): string {
    if (!res) return '';
    const phone = this.resolveSalonWhatsAppPhone();
    const rawDate = res.booking_date || res.date || '';
    let dateLabel = rawDate;
    if (rawDate) {
      const parsed = new Date(`${rawDate}T12:00:00`);
      if (!isNaN(parsed.getTime())) {
        dateLabel = new Intl.DateTimeFormat('es-CO', {
          weekday: 'long',
          day: 'numeric',
          month: 'long',
        }).format(parsed);
      }
    }
    const salonName = this.salonProfile()?.short_name || this.salonProfile()?.display_name || this.salonProfile()?.name || 'NÍTIDO';
    const serviceLabel = res.service_name || res.service?.name || 'Lavado de Casco';
    const timeLabel = (res.start_time || '').substring(0, 5);
    const msg = `*Confirmación de Servicio - ${salonName}*\n\n`
      + `Hola ${salonName}, confirmo mi reserva para la recogida de mi casco:\n\n`
      + `*Cliente:* ${res.client_name}\n`
      + `*Servicio:* ${serviceLabel}\n`
      + `*Fecha:* ${dateLabel}\n`
      + `*Recogida:* A partir de las ${timeLabel}\n`
      + `*Reserva:* #${res.appointment_number}\n\n`
      + `Quedo atento para coordinar la recogida.`;
    return `https://wa.me/${phone}?text=${encodeURIComponent(msg)}`;
  }
}
