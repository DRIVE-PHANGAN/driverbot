import type { VehicleSpecifications } from '@/lib/vehicleSpecifications';
import type { BookingStatus, PaginationLink } from './bookings';

export type VehiclePhoto = {
    id: number;
    url: string;
    thumbnail_url: string;
    alt_text: string | null;
    sort_order: number;
    is_primary: boolean;
};

export type CategoryOption = {
    id: number;
    name: string;
    type: string | null;
    is_active: boolean;
};

export type PresetOption = {
    id: number;
    name: string;
    vehicle_type: string | null;
    version: number;
};

export type VehicleListItem = {
    archived_at: string | null;
    unfinished_bookings_count: number;
    can_delete: boolean;
    id: number;
    external_code: string;
    name: string;
    type: string;
    inventory_code: string | null;
    plate_number?: string | null;
    plate_number_th?: string | null;
    chassis_number?: string | null;
    engine_number?: string | null;
    maintenance?: VehicleMaintenanceSummary | null;
    year: number | null;
    brand?: string | null;
    model?: string | null;
    engine_cc?: number | null;
    color?: string | null;
    abs?: boolean | null;
    seats?: number | null;
    transmission?: string | null;
    trim?: string | null;
    category: {
        id: number;
        name: string;
        is_active: boolean;
    } | null;
    is_active: boolean;
    is_visible_for_booking: boolean;
    sort_order: number;
    pricing_preset_id?: number | null;
    active_price_tiers_count: number;
    has_complete_pricing: boolean;
    photos_count: number;
    bookings_count: number;
    primary_photo: VehiclePhoto | null;
    icon_url?: string | null;
    updated_at: string | null;
};

export type VehiclePriceCell = {
    package_total: number | null;
    daily_rate: string | null;
    is_active: boolean;
    updated_at: string | null;
};

export type PricingTemplateOption = {
    key: string;
    label: string;
};

export type PricingPresetVehicleType = 'scooter' | 'car' | null;

export type PricingPresetPrices = Record<
    'high' | 'middle' | 'low',
    Record<'1d' | '7d' | '14d' | '21d' | 'month', number>
>;

export type PricingPresetSummary = {
    id: number;
    name: string;
    vehicle_type: PricingPresetVehicleType;
    version: number;
};

export type PricingCalendarState = {
    months: ('high' | 'middle' | 'low')[];
    revision: string | null;
    active: boolean;
    error?: string | null;
    message?: string;
};

export type PricingPreset = PricingPresetSummary & {
    sort_order?: number;
    linked_vehicles_count: number;
    linked_vehicle_ids: number[];
    prices: PricingPresetPrices;
    calculation_settings?: PricingCalculationSettings | null;
    stored_season_calendar?: unknown;
    calendar_revision?: string | null;
    created_at: string | null;
    updated_at: string | null;
};

export type PricingInterpolationMode =
    | 'linear'
    | 'delayed'
    | 'daily_rate'
    | 'package_rate'
    | 'late_discount'
    | 'early_discount';

export type PricingCalculationSettings = {
    algorithm: 'calculator-v1';
    rules: {
        step: number;
        mode: PricingInterpolationMode;
        holdDays: number;
        cap: boolean;
        monthly: boolean;
        monthlyStart: number;
        avg: boolean;
    };
    prefs: {
        linkMiddle: boolean;
        linkLow: boolean;
        roundSteps: Record<'high' | 'middle' | 'low', number[]>;
        discounts: Record<'middle' | 'low', number[]>;
        seasonCalendar: ('high' | 'middle' | 'low')[];
    };
    dayOverrides: Record<string, number>;
};

export type PricingFleetVehicle = {
    id: number;
    external_code: string;
    inventory_code: string | null;
    name: string;
    year: number | null;
    type: string;
    category: string | null;
    is_visible_for_booking: boolean;
    pricing_preset_id: number | null;
    preset_name: string | null;
    pricing_revision: number;
    algorithm: 'legacy' | 'calculator-v1';
    prices: Record<
        'high' | 'middle' | 'low',
        Record<'1d' | '7d' | '14d' | '21d' | 'month', VehiclePriceCell>
    >;
};

export type VehicleDetail = VehicleListItem &
    Partial<VehicleSpecifications> & {
        description: string | null;
        description_ru: string | null;
        description_ua: string | null;
        characteristics_text: string | null;
        emoji: string | null;
        pricing_profile: string | null;
        pricing_preset: PricingPresetSummary | null;
        pricing_revision: number;
        photos: VehiclePhoto[];
        pricing: Record<string, Record<string, VehiclePriceCell>>;
    };

export type CategoryItem = {
    id: number;
    code: string;
    name: string;
    vehicle_type: string | null;
    description: string | null;
    sort_order: number;
    is_active: boolean;
    vehicles_count: number;
    visible_vehicles_count: number;
};

export type PaginatedVehicles = {
    data: VehicleListItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
};

export type VehicleMaintenanceCategory = 'service' | 'oil' | 'tires' | 'repair';
export type VehicleMaintenanceItem =
    | 'oil'
    | 'tire_front'
    | 'tire_rear'
    | 'brakes'
    | 'battery'
    | 'service'
    | 'repair'
    | 'other'
    | 'tires';
export type VehicleCoverageKind = 'insurance' | 'compulsory' | 'tax';
export type VehicleCoverageStatus = 'ok' | 'soon' | 'expired';

export type VehicleMaintenanceRecord = {
    id: number;
    entry_on: string;
    category: VehicleMaintenanceCategory;
    item: VehicleMaintenanceItem;
    amount_thb: number;
    odometer_km: number | null;
    note: string | null;
};

export type VehicleCoverage = {
    id: number;
    kind: VehicleCoverageKind;
    provider: string | null;
    policy_number: string | null;
    starts_on: string | null;
    valid_until: string;
    cost_thb: number;
    note: string | null;
    in_finance: boolean;
    status: VehicleCoverageStatus;
    days_left: number;
};

export type VehicleCoverageSummary = {
    kind: VehicleCoverageKind;
    valid_until: string;
    status: VehicleCoverageStatus;
    days_left: number;
};

export type VehicleMaintenanceSummary = {
    items: Record<
        'oil' | 'tire_front' | 'tire_rear',
        VehicleMaintenanceRecord | null
    >;
    last_other: VehicleMaintenanceRecord | null;
    recent: VehicleMaintenanceRecord[];
    records_count: number;
    total_cost_thb: number;
    last_odometer_km: number | null;
    mileage: { km: number; on: string } | null;
    coverages: VehicleCoverageSummary[];
};

export type VehicleMaintenance = {
    plate_number: string | null;
    plate_number_th: string | null;
    chassis_number: string | null;
    engine_number: string | null;
    today: string;
    mileage_readings: VehicleMileageReading[];
    records: VehicleMaintenanceRecord[];
    coverages: VehicleCoverage[];
    summary: VehicleMaintenanceSummary;
};

export type VehicleMileageReading = {
    id: number;
    read_on: string;
    odometer_km: number;
    note: string | null;
};

/** A vehicle in the operators' Fleet (fleet-maintenance pages): no catalog or price data. */
export type FleetMaintenanceVehicle = {
    id: number;
    name: string;
    inventory_code: string | null;
    external_code: string;
    year: number | null;
    plate_number: string | null;
    plate_number_th: string | null;
    chassis_number: string | null;
    engine_number: string | null;
    is_active: boolean;
    icon_url: string | null;
};

export type VehicleBookingRow = {
    public_id: string;
    customer_name: string | null;
    status: BookingStatus;
    source: string;
    starts_on: string;
    ends_on: string;
    pickup_time: string | null;
    return_time: string | null;
    completed_at: string | null;
    total_days: number | null;
    final_total: number | null;
    currency: string | null;
};

export type VehicleBookings = {
    now: {
        state: 'free' | 'rented' | 'maintenance';
        label: string | null;
        booking_public_id: string | null;
        until: string | null;
        next_starts_at: string | null;
    };
    upcoming: VehicleBookingRow[];
    history: VehicleBookingRow[];
    history_total: number;
    counts: { completed: number; cancelled: number; total_days: number };
};
