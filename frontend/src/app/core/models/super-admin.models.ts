export interface PlatformAnalytics {
  tenants_count: number;
  active_tenants_count: number;
  users_count: number;
  total_appointments: number;
  confirmed_appointments_count?: number;
  total_deposits?: number;
  total_revenue: number;
  total_services?: number;
  infrastructure?: {
    db_connected: boolean;
    whatsapp_gateway: string;
    server_time: string;
    environment: string;
  };
  top_tenants?: SuperTenant[];
  recent_appointments?: Array<{
    id: number;
    appointment_number: string;
    client_name: string;
    client_phone: string | null;
    appointment_date: string;
    start_time: string;
    status: string;
    status_label: string;
    deposit_paid: number;
    total_amount: number;
    balance_due: number;
    payment_method: string;
    service?: { id: number; name: string } | null;
    tenant?: { id: number; name: string; slug: string; city?: string; primary_color?: string } | null;
  }>;
}

export interface SuperTenant {
  id: number;
  name: string;
  slug: string;
  short_name?: string | null;
  business_type?: string | null;
  domain?: string | null;
  logo_path?: string | null;
  primary_color?: string | null;
  phone?: string | null;
  whatsapp_number?: string | null;
  email?: string | null;
  city?: string | null;
  address?: string | null;
  schedule_summary?: string | null;
  specialties?: string | null;
  nequi_phone?: string | null;
  nequi_account_holder?: string | null;
  nequi_account_type?: string | null;
  nequi_qr_image?: string | null;
  bold_api_key?: string | null;
  bold_secret_key?: string | null;
  whatsapp_driver?: 'meta' | 'evolution' | 'log' | string | null;
  meta_phone_number_id?: string | null;
  meta_waba_id?: string | null;
  meta_verify_token?: string | null;
  meta_access_token?: string | null;
  plan_name?: string | null;
  subscription_status?: 'active' | 'trial' | 'suspended' | 'cancelled' | string | null;
  max_appointments_per_month?: number | null;
  max_concurrent_slots?: number | null;
  max_daily_capacity?: number | null;
  require_deposit?: boolean;
  is_active: boolean;
  appointments_count?: number;
  users_count?: number;
  whatsapp_configured?: boolean;
  created_at?: string;
}

export interface SuperUser {
  id: number;
  name: string;
  email: string;
  role: 'SUPER_ADMIN' | 'ADMIN' | 'CLIENT' | string;
  phone?: string | null;
  is_active: boolean;
  tenant_id: number | null;
  tenant_name?: string;
  tenant_slug?: string;
  tenant?: { id: number; name: string; slug: string } | null;
  created_at?: string;
}

export interface EmailTemplateItem {
  id: string;
  title: string;
  badge: string;
  badge_color: string;
  recipient: string;
  trigger: string;
  subject_example: string;
  description: string;
  variables: Record<string, string>;
}

export interface SmtpStatusInfo {
  mailer: string;
  host: string;
  port: number;
  encryption: string;
  from_address: string;
  username: string | null;
  is_configured: boolean;
}

export interface RecentAppointmentPreviewItem {
  id: number;
  appointment_number: string;
  client_name: string;
  service_name?: string | null;
  tenant_name?: string | null;
  label: string;
}

export interface EmailTemplatesCatalogData {
  templates: EmailTemplateItem[];
  smtp: SmtpStatusInfo;
  recent_appointments: RecentAppointmentPreviewItem[];
}

export interface EmailTemplatePreviewResult {
  key: string;
  subject: string;
  appointment_id: number;
  html: string;
}
