export interface Service {
  id: number;
  name: string;
  slug?: string;
  category?: string;
  description?: string;
  duration_minutes: number;
  base_price?: number;
  price?: number;
  deposit_amount: number;
  loyalty_stamps?: number;
  image_url?: string;
  is_active: boolean;
  is_favorite?: boolean;
  featured?: boolean;
  reviews_count?: number;
  average_rating?: number;
}

export interface AvailableSlot {
  start_time: string;
  end_time: string;
  start_formatted?: string;
  end_formatted?: string;
  formatted_start?: string;
  formatted_end?: string;
  duration_minutes?: number;
  is_continuous?: boolean;
  is_recommended?: boolean;
  available_spots?: number;
  max_spots?: number;
  daily_remaining?: number | null;
}

export interface AvailableDateItem {
  date: string;
  day_short: string;
  day_number: number;
  month_short: string;
  is_open: boolean;
  is_available: boolean;
  remaining_spots?: number | null;
  max_daily_capacity?: number | null;
  status_label?: string;
}

export interface ClientLoyaltySummary {
  stamps_count: number;
  stamps_per_reward: number;
  stamps_remaining: number;
  available_rewards: number;
  total_stamps_earned: number;
  total_rewards_redeemed: number;
  card_token?: string | null;
}

export interface ClientProfile {
  name: string;
  phone: string;
  email: string;
  instagram?: string;
  notes?: string;
  preferences?: string[];
  total_past_appointments?: number;
  is_vip?: boolean;
  is_recurring?: boolean;
  is_legacy?: boolean;
  is_new?: boolean;
  is_registered?: boolean;
  loyalty?: ClientLoyaltySummary | null;
}

export interface AppointmentBookingRequest {
  service_id: number;
  booking_date: string;
  start_time?: string;
  client_name: string;
  client_phone: string;
  client_email?: string;
  client_notes?: string;
  payment_method: 'NEQUI' | 'BOLD' | 'CASH';
  receipt_file?: File;
  use_loyalty_reward?: boolean;
}

export interface AppointmentResponse {
  success: boolean;
  message: string;
  data: {
    id: number;
    appointment_number: string;
    client_name: string;
    client_phone: string;
    service_name: string;
    booking_date: string;
    start_time: string;
    end_time: string;
    status: string;
    status_label?: string;
    payment_status: string;
    payment_method: string;
    total_price: number;
    total_amount?: number;
    deposit_amount: number;
    balance_due: number;
    is_loyalty_reward?: boolean;
    whatsapp_link?: string;
    receipt_path?: string;
  };
}

export interface NequiInfoResponse {
  success: boolean;
  data: {
    account_number: string;
    account_holder: string;
    holder_name?: string;
    raw_account_number?: string;
    account_type?: string;
    qr_code_url?: string;
    qr_image_url?: string;
    instructions: string | string[];
    fee_discount_notice?: string;
  };
}

export interface SalonProfile {
  id?: number;
  name: string;
  full_name?: string;
  short_name?: string;
  display_name: string;
  business_type: string;
  slug: string;
  domain?: string;
  city: string;
  address?: string;
  phone?: string;
  whatsapp_number?: string;
  whatsapp_url: string;
  email?: string;
  specialties: string;
  schedule_summary: string;
  primary_color?: string;
  logo_path?: string | null;
  logo_url?: string | null;
  is_bold_enabled?: boolean;
  max_concurrent_slots?: number;
  max_daily_capacity?: number | null;
  require_deposit?: boolean;
  working_days?: number[];
}

export interface PublicReview {
  id: number;
  client_name: string;
  service_id?: number | null;
  service_name: string;
  rating: number;
  comment: string | null;
  is_featured?: boolean;
  created_at?: string;
  date_formatted?: string;
}

export interface PublicReviewsData {
  summary: {
    average_rating: number;
    total_reviews: number;
  };
  reviews: PublicReview[];
  meta?: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface AppointmentReviewContext {
  appointment_number: string;
  client_name: string;
  client_short_name: string;
  service_name: string;
  date_formatted: string | null;
  status: string;
  can_review: boolean;
  already_reviewed: boolean;
  review: {
    rating: number;
    comment: string | null;
    client_name: string;
    created_at?: string;
    date_formatted?: string;
  } | null;
  business: {
    name: string;
    business_type: string;
    logo_url: string | null;
  };
}

export interface SubmitReviewPayload {
  token: string;
  rating: number;
  comment?: string;
  client_name?: string;
}

export interface PublicLoyaltyTransaction {
  id: number;
  type: 'earn' | 'redeem' | 'refund' | 'manual_adjust' | string;
  stamps_delta: number;
  rewards_delta: number;
  description: string;
  created_at?: string | null;
}

export interface PublicLoyaltyCard {
  card_token: string;
  customer_name: string;
  masked_phone: string;
  stamps_count: number;
  stamps_per_reward: number;
  stamps_remaining: number;
  available_rewards: number;
  total_stamps_earned: number;
  total_rewards_redeemed: number;
  last_stamp_at?: string | null;
  business: {
    name: string;
    logo_url?: string | null;
  };
  transactions: PublicLoyaltyTransaction[];
}



