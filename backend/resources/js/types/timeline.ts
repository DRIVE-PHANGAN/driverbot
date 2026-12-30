export type TimelineOccupancyStatus =
    'pending' | 'approved' | 'active' | 'completed' | 'maintenance';

export type TimelineStatusColors = Partial<
    Record<TimelineOccupancyStatus, string>
>;

export type TimelineDate = {
    date: string;
    day: number;
    weekday: string;
    month: string;
    is_weekend: boolean;
    is_today: boolean;
};

export type TimelineOccupancy = {
    id: number | string;
    type: 'booking' | 'maintenance';
    status: TimelineOccupancyStatus;
    label: string;
    starts_on: string;
    ends_on: string;
    start_index: number;
    span_days: number;
    continues_before: boolean;
    continues_after: boolean;
    booking_public_id: string | null;
    starts_at?: string | null;
    ends_at?: string | null;
    interval_precision?: 'exact' | 'conservative' | 'maintenance';
    is_history?: boolean;
    blocks_availability?: boolean;
    scheduled_starts_on?: string;
    scheduled_ends_on?: string;
    completed_at?: string | null;
    completion_time_verified?: boolean;
    return_time_recorded?: boolean;
};

export type TimelineVehicle = {
    id: number;
    name: string;
    type: string;
    inventory_code: string | null;
    is_active: boolean;
    is_visible: boolean;
    icon_url?: string | null;
    category: { id: number; name: string } | null;
    occupancies: TimelineOccupancy[];
    partial_day_indices?: number[];
    blocked_ranges: Array<{
        start_index: number;
        span_days: number;
    }>;
};

export type TimelineData = {
    range: {
        starts_on: string;
        ends_on: string;
        days: number;
        today: string;
    };
    dates: TimelineDate[];
    rows: TimelineVehicle[];
    stats: {
        vehicles: number;
        occupied: number;
        available: number;
        occupancies: number;
    };
};

export type TimelineFilters = {
    starts_on: string;
    ends_on: string;
    vehicle_type: string;
    category_id: number | null;
    vehicle_id: number | null;
    visibility: string;
    status: string;
    available_only: boolean;
};

export type TimelineBookingSelection = {
    vehicleId: number;
    vehicleName: string;
    startsOn: string;
    endsOn: string;
};

export type TimelineOptions = {
    vehicle_types: string[];
    statuses: TimelineOccupancyStatus[];
    categories: Array<{
        id: number;
        name: string;
        vehicle_type: string;
    }>;
    vehicles: Array<{
        id: number;
        name: string;
        type: string;
        category_id: number | null;
        is_active: boolean;
        is_visible: boolean;
    }>;
};
