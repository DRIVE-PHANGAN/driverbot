export type VehicleSpecifications = {
    brand: string | null;
    model: string | null;
    engine_cc: number | null;
    color: string | null;
    abs: boolean | null;
    seats: number | null;
    transmission: 'automatic' | 'manual' | 'semi_automatic' | null;
    trim: string | null;
    bags: number | null;
    bluetooth: boolean | null;
    rear_camera: boolean | null;
    hybrid: boolean | null;
};

export type VehicleSpecificationFields = {
    brand: string;
    model: string;
    engine_cc: number | string;
    color: string;
    abs: number | null;
    seats: number | string;
    transmission: string | null;
    trim: string;
    bags: number | string;
    bluetooth: number | null;
    rear_camera: number | null;
    hybrid: number | null;
};

export function vehicleSpecificationFields(
    source?: Partial<VehicleSpecifications>,
): VehicleSpecificationFields {
    return {
        brand: source?.brand ?? '',
        model: source?.model ?? '',
        engine_cc: source?.engine_cc ?? '',
        color: source?.color ?? '',
        abs: source?.abs == null ? null : source.abs ? 1 : 0,
        seats: source?.seats ?? '',
        transmission: source?.transmission ?? null,
        trim: source?.trim ?? '',
        bags: source?.bags ?? '',
        bluetooth: flag(source?.bluetooth),
        rear_camera: flag(source?.rear_camera),
        hybrid: flag(source?.hybrid),
    };
}

function flag(value: boolean | null | undefined): number | null {
    return value == null ? null : value ? 1 : 0;
}

const unflag = (value: number | null) => (value === null ? null : value === 1);

function blankToNull(value: string | number | null): string | number | null {
    return typeof value === 'string' ? value.trim() || null : value;
}

export function vehicleSpecificationPayload(
    fields: VehicleSpecificationFields,
) {
    return {
        brand: blankToNull(fields.brand),
        model: blankToNull(fields.model),
        engine_cc: blankToNull(fields.engine_cc),
        color: blankToNull(fields.color),
        abs: fields.abs === null ? null : fields.abs === 1,
        seats: blankToNull(fields.seats),
        transmission: blankToNull(fields.transmission),
        trim: blankToNull(fields.trim),
        bags: blankToNull(fields.bags),
        bluetooth: unflag(fields.bluetooth),
        rear_camera: unflag(fields.rear_camera),
        hybrid: unflag(fields.hybrid),
    };
}
