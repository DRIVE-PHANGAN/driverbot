export type BookingStatus =
    | 'process'
    | 'pending'
    | 'approved'
    | 'active'
    | 'completed'
    | 'cancelled'
    | 'cancelled_by_client'
    | 'cancelled_unavailable'
    | 'expired'
    | 'no_show';

export type BookingSource =
    | 'telegram'
    | 'admin_phone'
    | 'admin_whatsapp'
    | 'admin_instagram'
    | 'admin_manual'
    | 'website';

export type BookingExtensionContext = {
    base_snapshot: {
        id: number;
        version: number;
        final_total: number;
        total_days: number;
        currency: string;
    };
    previous: {
        ends_on: string;
        return_time: string | null;
        status: BookingStatus;
    };
    expected_state: string;
};
export type BookingExtension = {
    id: number;
    base_price_snapshot_id: number;
    result_price_snapshot_id: number;
    previous_total: number;
    surcharge: number;
    new_total: number;
    added_days: number;
    total_days: number;
    currency: string;
    previous_ends_on: string;
    previous_return_time: string | null;
    ends_on: string;
    return_time: string | null;
    reason: string;
    created_at: string;
    actor: { id: number | null; name: string };
};

export type BookingPrice = {
    total_days?: number;
    final_total: number;
    calculated_total: string;
    rounded_total?: number | null;
    currency: string;
    pricing_source: string;
    extension?: BookingExtension | null;
};

export type BookingListItem = {
    public_id: string;
    status: BookingStatus;
    source: BookingSource;
    customer: {
        id: number;
        name: string;
        phone: string | null;
        telegram: string | null;
        contacts?: Array<{
            type: string;
            value: string;
            verified: boolean;
            source?: string;
        }>;
        preferred_contact_channel?: string | null;
    };
    vehicle: {
        id: number;
        name: string;
        type: string;
        inventory_code: string | null;
        icon_url?: string | null;
    };
    starts_on: string;
    ends_on: string;
    pickup_time: string | null;
    return_time: string | null;
    total_days: number;
    price?: BookingPrice | null;
    documents_count?: number;
    client_comment: string | null;
    admin_note?: string | null;
    deposit_note?: string | null;
    next_event?: BookingNextEvent | null;
    created_at: string | null;
    updated_at: string | null;
    /** Set when the rental has a bike swap: the row already shows the whole rental. */
    swap?: { bikes: number; pieces: number } | null;
};

/** The next pickup (pending / approved) or return (active) of an open booking. */
export type BookingNextEvent = {
    type: 'pickup' | 'return';
    date: string;
    time: string | null;
    overdue: boolean;
    late: boolean;
    delivery_required: boolean;
    delivery_address: string | null;
};

export type PaginationLink = {
    url: string | null;
    label: string;
    active: boolean;
};

export type PaginatedBookings = {
    data: BookingListItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
};

export type PriceBreakdownItem = {
    season: string;
    days: number;
    tier: string;
    package_total: number;
    anchor_days: number;
    daily_rate: string;
    subtotal: string;
    calculation?: {
        algorithm: 'calculator-v2' | 'calculator-v3';
        start_date: string;
        end_date: string;
        months: number;
        days: number;
        season: string;
        season_days: Record<string, number>;
        tied_seasons: string[];
        monthly_rate: number;
        subtotal: number;
        manual_total: boolean;
        base_total: number;
        total_override: number | null;
        remainder_days?: number;
        monthly_proration_days?: number;
        automatic_blocks?: Array<{
            start_date: string;
            end_date: string;
            months: number;
            days: number;
            season: string;
            subtotal: number;
            monthly_rate: number;
            monthly_proration_days?: number;
        }>;
    };
};

export type PriceQuote = {
    vehicle_id: number;
    start_date: string;
    end_date: string;
    total_days: number;
    tier_key: string;
    calculated_total: string;
    rounded_total: number;
    final_total: number;
    currency: string;
    breakdown: PriceBreakdownItem[];
};

export type BookingPriceSnapshot = BookingPrice & {
    version: number;
    total_days: number;
    tier_key: string;
    rounded_total: number;
    manual_total: number | null;
    override_reason: string | null;
    breakdown: PriceBreakdownItem[];
    calculated_at: string | null;
    overridden_by_admin: { id: number; name: string } | null;
};

export type BookingDetail = BookingListItem & {
    passport_held_as_deposit: boolean;
    incident_amount_thb: string | null;
    incident_reason: string | null;
    extension_context?: BookingExtensionContext | null;
    extensions?: BookingExtension[];
    vehicle_changes?: Array<{
        id: number;
        from: string;
        to: string;
        price_mode: 'keep' | 'new';
        previous_total: number | null;
        final_total: number | null;
        actor_name: string | null;
        created_at: string | null;
    }>;
    reoffers?: {
        offered: Array<{
            public_id: string;
            vehicle_name: string;
            actor_name: string | null;
            created_at: string | null;
        }>;
        replaces: { public_id: string; vehicle_name: string } | null;
    };
    vehicle_photos?: Array<{ id: number; url: string; alt: string }>;
    vehicle_calendar?: {
        from: string;
        to: string;
        days: Array<{
            date: string;
            state: 'this' | 'busy' | 'request' | 'conflict' | 'free';
            booking: string | null;
        }>;
    } | null;
    completed_at?: string | null;
    completion_history_id?: number | null;
    completion_is_early?: boolean;
    planned_return?: { date: string; at: string | null; timezone: string };
    vehicle_photo_url: string | null;
    /** Office WhatsApp (https://wa.me/…) for the QR on the share card. */
    share_whatsapp_url?: string | null;
    share_telegram_url?: string | null;
    share_maps_url?: string | null;
    details_version: number;
    payments: Record<
        'prepayment' | 'deposit',
        {
            amount: string | null;
            currency: string | null;
            received: boolean;
            received_at: string | null;
        }
    >;
    cancellation_reason: string | null;
    no_show_reason: string | null;
    options: {
        helmets_quantity: number;
        delivery_required: boolean;
        delivery_address: string | null;
        delivery_start_fee_thb: number | null;
        delivery_finish_fee_thb: number | null;
    };
    terms: {
        version: string | null;
        accepted_at: string | null;
    } | null;
    pending_expires_at: string | null;
    created_by_admin: { id: number; name: string } | null;
    created_by?: { kind: string; name: string | null };
    change_log: Array<{
        id: number;
        action: string;
        actor_type: string;
        actor_name: string | null;
        fields: string[];
        old: Record<string, string | number | boolean | null>;
        new: Record<string, string | number | boolean | null>;
        created_at: string | null;
    }>;
    price_snapshots: BookingPriceSnapshot[];
    status_history: Array<{
        id: number;
        from_status: BookingStatus | null;
        to_status: BookingStatus;
        actor_type: string;
        actor_name: string | null;
        reason: string | null;
        context: Record<string, unknown> | null;
        created_at: string | null;
    }>;
    documents: Array<{
        id: number;
        type: string;
        filename: string;
        download_url: string;
        created_at: string | null;
    }>;
    actions: Record<
        | 'approve'
        | 'reject'
        | 'activate'
        | 'complete'
        | 'cancel'
        | 'no_show'
        | 'change_dates'
        | 'edit_note'
        | 'recalculate_price'
        | 'override_price',
        boolean
    > & {
        restore_completion?: boolean;
        change_vehicle?: boolean;
        reoffer?: boolean;
        extend?: boolean;
        offer_link?: boolean;
        add_vehicle?: boolean;
        approve_group?: boolean;
        swap_vehicle?: boolean;
    };
    group?: BookingGroupSummary | null;
    swap_chain?: BookingSwapChain | null;
};

/** An action picked in the timeline menu that the booking window opens. */
export type BookingWindowAction =
    | 'approve'
    | 'activate'
    | 'complete'
    | 'dates'
    | 'cancel'
    | 'no_show'
    | 'price';

/** What was picked in the timeline booking menu. */
export type TimelineBookingMenuPick =
    | { kind: 'view' }
    | { kind: 'edit'; action: BookingWindowAction | null }
    | { kind: 'page' };

/** One rental split by bike swaps: each piece is its own booking with its own bike and dates. */
export type BookingSwapChain = {
    total: { final_total: number; currency: string } | null;
    starts_on: string | null;
    ends_on: string | null;
    bookings: Array<{
        public_id: string;
        vehicle_name: string;
        status: BookingStatus;
        starts_on: string;
        ends_on: string;
        pickup_time: string | null;
        return_time: string | null;
        final_total: number | null;
        currency: string | null;
        total_days: number | null;
        current: boolean;
        removed: boolean;
    }>;
};

/** Several bikes booked together: each is its own booking sharing one offer. */
export type BookingGroupSummary = {
    public_id: string;
    same_period: boolean;
    total: { final_total: number; currency: string } | null;
    bookings: Array<{
        public_id: string;
        vehicle_id: number;
        vehicle_name: string;
        status: BookingStatus;
        starts_on: string;
        ends_on: string;
        final_total: number | null;
        currency: string | null;
        current: boolean;
        removed: boolean;
    }>;
};

export type BookingReviewDetail = BookingListItem &
    Pick<
        BookingDetail,
        | 'pending_expires_at'
        | 'options'
        | 'actions'
        | 'completion_is_early'
        | 'planned_return'
    > & {
        status_history: Array<
            Pick<
                BookingDetail['status_history'][number],
                'from_status' | 'to_status' | 'created_at'
            >
        >;
    };
