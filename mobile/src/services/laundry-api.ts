import { getStoredAuthToken } from './auth-token-storage';
import { apiClient } from './api-client';

export type PricingType = 'per_kilo' | 'per_item';

export type BookingService = {
  id: number;
  name: string;
  pricingType: PricingType;
  price: number;
  description: string;
};

export type AvailableTimeSlot = {
  id: number;
  date: string;
  startTime: string;
  endTime: string;
  remaining: number;
};

export const ORDER_STATUSES = [
  'Booked',
  'Received',
  'Washing',
  'Drying',
  'Ironing and Folding',
  'Ready for Claim',
  'Completed',
  'Cancelled',
] as const;

export type OrderStatus = (typeof ORDER_STATUSES)[number];

export type CustomerOrder = {
  orderNo: string;
  serviceId: number;
  serviceName: string;
  pricingType: PricingType;
  servicePrice: number;
  slotId: number;
  slotDate: string;
  startTime: string;
  endTime: string;
  estimatedQuantity: number;
  actualQuantity: number | null;
  totalPrice: number;
  status: OrderStatus;
  notes: string | null;
  createdAt: string;
};

export type CreateOrderResult = {
  orderNo: string;
  serviceId: number;
  slotId: number;
  pricingType: PricingType;
  quantity: number;
  totalPrice: number;
  status: OrderStatus;
  notes: string | null;
};

type CreateOrderInput = {
  serviceId: number;
  slotId: number;
  quantity: number;
  notes?: string;
};

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function parseId(value: unknown, field: string): number {
  const parsed = typeof value === 'number'
    ? value
    : typeof value === 'string' && /^[1-9]\d*$/.test(value)
      ? Number(value)
      : Number.NaN;
  if (!Number.isSafeInteger(parsed) || parsed <= 0) {
    throw new Error(`The server returned an invalid ${field}.`);
  }
  return parsed;
}

function parseNumber(value: unknown, field: string): number {
  const parsed = typeof value === 'number'
    ? value
    : typeof value === 'string' && value.trim() !== ''
      ? Number(value)
      : Number.NaN;
  if (!Number.isFinite(parsed)) {
    throw new Error(`The server returned an invalid ${field}.`);
  }
  return parsed;
}

function parsePricingType(value: unknown): PricingType {
  if (value !== 'per_kilo' && value !== 'per_item') {
    throw new Error('The server returned an unsupported service pricing type.');
  }
  return value;
}

function parseStatus(value: unknown): OrderStatus {
  if (typeof value !== 'string' || !ORDER_STATUSES.includes(value as OrderStatus)) {
    throw new Error('The server returned an unsupported order status.');
  }
  return value as OrderStatus;
}

function parseDate(value: unknown, field: string): string {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    throw new Error(`The server returned an invalid ${field}.`);
  }
  return value;
}

function parseTime(value: unknown, field: string): string {
  if (typeof value !== 'string' || !/^\d{2}:\d{2}:\d{2}$/.test(value)) {
    throw new Error(`The server returned an invalid ${field}.`);
  }
  return value;
}

function parseNullableNumber(value: unknown, field: string): number | null {
  return value === null || value === undefined ? null : parseNumber(value, field);
}

async function authenticatedConfig() {
  const token = await getStoredAuthToken();
  if (!token) {
    throw new Error('Your saved session is missing. Please sign in again.');
  }
  return { headers: { Authorization: `Bearer ${token}` } };
}

function parseService(value: unknown): BookingService | null {
  if (!isRecord(value) || typeof value.name !== 'string') {
    throw new Error('The server returned an invalid service.');
  }
  const isActive = value.is_active === true || value.is_active === 1;
  const isAddon = value.is_addon === true || value.is_addon === 1;
  if (!isActive || isAddon) return null;
  return {
    id: parseId(value.id, 'service identifier'),
    name: value.name,
    pricingType: parsePricingType(value.pricing_type),
    price: parseNumber(value.price, 'service price'),
    description: typeof value.description === 'string' ? value.description : '',
  };
}

function parseSlot(value: unknown): AvailableTimeSlot {
  if (!isRecord(value)) {
    throw new Error('The server returned an invalid time slot.');
  }
  return {
    id: parseId(value.id, 'time slot identifier'),
    date: parseDate(value.slot_date, 'time slot date'),
    startTime: parseTime(value.start_time, 'time slot start time'),
    endTime: parseTime(value.end_time, 'time slot end time'),
    remaining: parseNumber(value.remaining, 'remaining time slot capacity'),
  };
}

function parseOrder(value: unknown): CustomerOrder {
  if (!isRecord(value) || typeof value.order_no !== 'string' ||
      typeof value.service_name !== 'string' ||
      typeof value.created_at !== 'string') {
    throw new Error('The server returned an invalid customer order.');
  }
  return {
    orderNo: value.order_no,
    serviceId: parseId(value.service_id, 'service identifier'),
    serviceName: value.service_name,
    pricingType: parsePricingType(value.pricing_type),
    servicePrice: parseNumber(value.service_price, 'service price'),
    slotId: parseId(value.slot_id, 'time slot identifier'),
    slotDate: parseDate(value.slot_date, 'time slot date'),
    startTime: parseTime(value.start_time, 'time slot start time'),
    endTime: parseTime(value.end_time, 'time slot end time'),
    estimatedQuantity: parseNumber(value.est_weight, 'estimated quantity'),
    actualQuantity: parseNullableNumber(value.actual_weight, 'actual quantity'),
    totalPrice: parseNumber(value.total_price, 'order total'),
    status: parseStatus(value.status),
    notes: typeof value.notes === 'string' ? value.notes : null,
    createdAt: value.created_at,
  };
}

export async function getBookingServices(): Promise<BookingService[]> {
  const response = await apiClient.get<unknown>('/services', await authenticatedConfig());
  if (!Array.isArray(response.data)) {
    throw new Error('The server returned an invalid service list.');
  }
  return response.data.map(parseService)
    .filter((service): service is BookingService => service !== null);
}

export async function getAvailableTimeSlots(): Promise<AvailableTimeSlot[]> {
  const response = await apiClient.get<unknown>('/services/slots', await authenticatedConfig());
  if (!Array.isArray(response.data)) {
    throw new Error('The server returned an invalid time slot list.');
  }
  return response.data.map(parseSlot).filter((slot) => slot.remaining > 0);
}

export async function createCustomerOrder(input: CreateOrderInput): Promise<CreateOrderResult> {
  const response = await apiClient.post<unknown>(
    '/orders',
    {
      service_id: input.serviceId,
      slot_id: input.slotId,
      est_weight: input.quantity,
      ...(input.notes ? { notes: input.notes } : {}),
    },
    await authenticatedConfig(),
  );
  const value: unknown = response.data;
  if (!isRecord(value) || typeof value.order_no !== 'string') {
    throw new Error('The server returned an invalid booking confirmation.');
  }
  const status = parseStatus(value.status);
  return {
    orderNo: value.order_no,
    serviceId: parseId(value.service_id, 'service identifier'),
    slotId: parseId(value.slot_id, 'time slot identifier'),
    pricingType: parsePricingType(value.pricing_type),
    quantity: parseNumber(value.quantity, 'booking quantity'),
    totalPrice: parseNumber(value.total_price, 'order total'),
    status,
    notes: typeof value.notes === 'string' ? value.notes : null,
  };
}

export async function getCustomerOrders(): Promise<CustomerOrder[]> {
  const response = await apiClient.get<unknown>('/orders/mine', await authenticatedConfig());
  if (!isRecord(response.data) || !Array.isArray(response.data.orders)) {
    throw new Error('The server returned an invalid order history.');
  }
  return response.data.orders.map(parseOrder);
}

export function getOrderStatusLabel(status: OrderStatus): string {
  const labels: Record<OrderStatus, string> = {
    Booked: 'Booked',
    Received: 'Received',
    Washing: 'Washing',
    Drying: 'Drying',
    'Ironing and Folding': 'Folding',
    'Ready for Claim': 'Ready',
    Completed: 'Picked up',
    Cancelled: 'Cancelled',
  };
  return labels[status];
}
