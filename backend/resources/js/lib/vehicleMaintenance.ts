import type { VehicleMaintenanceItem } from '@/types';

/** English labels (translated with t()) for what a service entry was about. */
export const maintenanceItemLabels: Record<VehicleMaintenanceItem, string> = {
    oil: 'Oil change',
    tire_front: 'Front tire',
    tire_rear: 'Rear tire',
    brakes: 'Brakes',
    battery: 'Battery',
    service: 'Service',
    repair: 'Repair',
    other: 'Other',
    // Entries typed on the Finance pages before the side was known.
    tires: 'Tires',
};

/** Parts an admin can pick in the form, in the order they are shown. */
export const selectableMaintenanceItems: Exclude<
    VehicleMaintenanceItem,
    'tires'
>[] = [
    'oil',
    'tire_front',
    'tire_rear',
    'brakes',
    'battery',
    'service',
    'repair',
    'other',
];
