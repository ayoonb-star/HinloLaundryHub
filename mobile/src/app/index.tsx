import { Redirect, router } from 'expo-router';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ActivityIndicator, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';

import { ActionButton, AppScreen, Card, ChoiceButton, Colors, PageHeader, Pill, Row, SectionTitle, money } from '@/components/laundry-ui';
import { useLaundry } from '@/context/laundry-context';
import type { LaundryService } from '@/context/laundry-context';
import { useAuth } from '@/context/auth-context';
import { getApiErrorMessage } from '@/services/api-client';
import {
  createCustomerOrder,
  getAvailableTimeSlots,
  getBookingServices,
} from '@/services/laundry-api';
import type { AvailableTimeSlot, BookingService } from '@/services/laundry-api';

function formatTime(value: string) {
  const [hourText, minute] = value.split(':');
  const hour = Number(hourText);
  return `${hour % 12 || 12}:${minute} ${hour < 12 ? 'AM' : 'PM'}`;
}

function formatSlot(slot: AvailableTimeSlot) {
  return `${formatTime(slot.startTime)} - ${formatTime(slot.endTime)}`;
}

function formatDateValue(value: string) {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day).toLocaleDateString('en-PH', {
    month: 'short',
    day: 'numeric',
  });
}

function formatDateLabel(value: string) {
  const [year, month, day] = value.split('-').map(Number);
  const date = new Date(year, month - 1, day);
  const today = new Date();
  const tomorrow = new Date();
  tomorrow.setDate(today.getDate() + 1);
  if (date.toDateString() === today.toDateString()) return 'Today';
  if (date.toDateString() === tomorrow.toDateString()) return 'Tomorrow';
  return date.toLocaleDateString('en', { weekday: 'short' });
}

function fetchBookingOptions() {
  return Promise.all([getBookingServices(), getAvailableTimeSlots()]);
}

export default function BookingScreen() {
  const { createBooking } = useLaundry();
  const { user } = useAuth();
  const [services, setServices] = useState<BookingService[]>([]);
  const [slots, setSlots] = useState<AvailableTimeSlot[]>([]);
  const [serviceId, setServiceId] = useState<number | null>(null);
  const [quantity, setQuantity] = useState(7);
  const [requestedDate, setRequestedDate] = useState<string | null>(null);
  const [selectedSlotId, setSelectedSlotId] = useState<number | null>(null);
  const [notes, setNotes] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [submissionError, setSubmissionError] = useState<string | null>(null);
  const submittingRef = useRef(false);

  const applyBookingOptions = useCallback((nextServices: BookingService[], nextSlots: AvailableTimeSlot[]) => {
    setServices(nextServices);
    setSlots(nextSlots);
    const selectedService = nextServices[0];
    setServiceId(selectedService?.id ?? null);
    setQuantity(selectedService?.pricingType === 'per_item' ? 2 : 7);
    setRequestedDate(null);
    setSelectedSlotId(null);
  }, []);

  useEffect(() => {
    let active = true;
    fetchBookingOptions()
      .then(([nextServices, nextSlots]) => {
        if (active) applyBookingOptions(nextServices, nextSlots);
      })
      .catch((error: unknown) => {
        if (active) setLoadError(getApiErrorMessage(error));
      })
      .finally(() => {
        if (active) setIsLoading(false);
      });
    return () => {
      active = false;
    };
  }, [applyBookingOptions]);

  const service = services.find((item) => item.id === serviceId);
  const isWeightBased = service?.pricingType === 'per_kilo';
  const increment = isWeightBased ? 0.5 : 1;
  const minimum = isWeightBased ? 5 : 1;
  const serviceTotal = service ? quantity * service.price : 0;
  const availableDates = useMemo(
    () => [...new Set(slots.map((slot) => slot.date))].slice(0, 3),
    [slots],
  );
  const selectedDate = requestedDate && availableDates.includes(requestedDate)
    ? requestedDate
    : availableDates[0] ?? null;
  const dateSlots = selectedDate ? slots.filter((slot) => slot.date === selectedDate) : [];
  const selectedSlot = dateSlots.find((slot) => slot.id === selectedSlotId) ?? dateSlots[0] ?? null;

  if (user && user.role !== 'client') {
    return <Redirect href={user.role === 'admin' ? '/admin' : '/staff'} />;
  }

  const changeService = (next: BookingService) => {
    setServiceId(next.id);
    setQuantity(next.pricingType === 'per_kilo' ? 7 : 2);
  };

  const changeQuantity = (delta: number) => {
    setQuantity((current) => Math.max(minimum, Number((current + delta).toFixed(1))));
  };

  const retryLoadingOptions = async () => {
    setIsLoading(true);
    setLoadError(null);
    try {
      const [nextServices, nextSlots] = await fetchBookingOptions();
      applyBookingOptions(nextServices, nextSlots);
    } catch (error) {
      setLoadError(getApiErrorMessage(error));
    } finally {
      setIsLoading(false);
    }
  };

  const confirmBooking = async () => {
    if (!service || !selectedSlot || submittingRef.current) return;
    submittingRef.current = true;
    setIsSubmitting(true);
    setSubmissionError(null);
    try {
      const result = await createCustomerOrder({
        serviceId: service.id,
        slotId: selectedSlot.id,
        quantity,
        ...(notes.trim() ? { notes: notes.trim() } : {}),
      });
      const laundryService: LaundryService = {
        id: service.id,
        name: service.name,
        rate: service.price,
        unit: service.pricingType === 'per_kilo' ? 'kg' : 'item',
      };
      createBooking({
        reference: result.orderNo,
        service: laundryService,
        quantity: result.quantity,
        addons: [],
        addonTotal: 0,
        discountRate: 0,
        date: formatDateValue(selectedSlot.date),
        slot: formatSlot(selectedSlot),
        notes: result.notes ?? '',
      });
      router.navigate('/orders');
    } catch (error) {
      setSubmissionError(getApiErrorMessage(error));
    } finally {
      submittingRef.current = false;
      setIsSubmitting(false);
    }
  };

  if (isLoading) {
    return (
      <AppScreen>
        <PageHeader eyebrow="LabadaHub" title="Book a wash" detail="Impalambong Main Branch · Open today until 7:00 PM" />
        <Card style={styles.stateCard}>
          <ActivityIndicator color={Colors.primary} />
          <Text style={styles.description}>Loading services and available times...</Text>
        </Card>
      </AppScreen>
    );
  }

  if (loadError) {
    return (
      <AppScreen>
        <PageHeader eyebrow="LabadaHub" title="Book a wash" detail="Impalambong Main Branch · Open today until 7:00 PM" />
        <Card style={styles.stateCard}>
          <Text accessibilityRole="alert" style={styles.errorText}>{loadError}</Text>
          <ActionButton onPress={() => void retryLoadingOptions()}>Try again</ActionButton>
        </Card>
      </AppScreen>
    );
  }

  if (!service) {
    return (
      <AppScreen>
        <PageHeader eyebrow="LabadaHub" title="Book a wash" detail="Impalambong Main Branch · Open today until 7:00 PM" />
        <Card style={styles.stateCard}>
          <Text style={styles.serviceName}>No active services are available right now.</Text>
        </Card>
      </AppScreen>
    );
  }

  return (
    <AppScreen>
      <PageHeader eyebrow="LabadaHub" title="Book a wash" detail="Impalambong Main Branch · Open today until 7:00 PM" />

      <Card>
        <SectionTitle title="Choose a service" detail="Clear, per-kilo and per-item pricing" />
        <View style={styles.list}>
          {services.map((item) => (
            <ChoiceButton key={item.id} selected={service.id === item.id} onPress={() => changeService(item)}>
              <Row style={styles.serviceTop}>
                <Text style={styles.serviceName}>{item.name}</Text>
                <Text style={styles.rate}>{money(item.price)}<Text style={styles.perUnit}> / {item.pricingType === 'per_kilo' ? 'kg' : 'item'}</Text></Text>
              </Row>
              {item.description ? <Text style={styles.description}>{item.description}</Text> : null}
            </ChoiceButton>
          ))}
        </View>
      </Card>

      <Card>
        <SectionTitle title="Estimated load" detail="Final price is confirmed after weighing at drop-off" />
        <View style={styles.quantityRow}>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Decrease load"
            onPress={() => changeQuantity(-increment)}
            style={styles.stepButton}>
            <Text style={styles.stepText}>−</Text>
          </Pressable>
          <View style={styles.quantityValue}>
            <Text style={styles.quantity}>{quantity.toFixed(1)}</Text>
            <Text style={styles.unitLabel}>{isWeightBased ? 'KILOGRAMS' : 'ITEMS'}</Text>
          </View>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Increase load"
            onPress={() => changeQuantity(increment)}
            style={[styles.stepButton, styles.stepButtonActive]}>
            <Text style={[styles.stepText, styles.stepTextActive]}>+</Text>
          </Pressable>
        </View>
      </Card>

      <Card>
        <SectionTitle title="Drop-off schedule" detail="Choose a date and an available intake window" />
        <View style={styles.wrapRow}>
          {availableDates.map((date) => (
            <ChoiceButton
              key={date}
              selected={selectedDate === date}
              onPress={() => { setRequestedDate(date); setSelectedSlotId(null); }}>
              <Text style={[styles.dateLabel, selectedDate === date && styles.selectedText]}>{formatDateLabel(date)}</Text>
              <Text style={styles.dateValue}>{formatDateValue(date)}</Text>
            </ChoiceButton>
          ))}
        </View>
        <View style={styles.list}>
          {dateSlots.length ? dateSlots.map((slot) => (
            <ChoiceButton
              key={slot.id}
              selected={selectedSlot?.id === slot.id}
              onPress={() => setSelectedSlotId(slot.id)}>
              <Row style={styles.slotRow}>
                <View style={styles.slotText}>
                  <Text style={styles.serviceName}>{formatSlot(slot)}</Text>
                  <Text style={styles.description}>{slot.remaining} spaces remaining</Text>
                </View>
                <Pill tone={slot.remaining < 3 ? 'amber' : 'green'}>{slot.remaining} LEFT</Pill>
              </Row>
            </ChoiceButton>
          )) : (
            <Text style={styles.description}>No available time slots for this date.</Text>
          )}
        </View>
      </Card>

      <Card>
        <SectionTitle title="Special wash notes" detail="Optional instructions for our laundry team" />
        <TextInput
          accessibilityLabel="Special wash notes"
          multiline
          maxLength={255}
          numberOfLines={3}
          value={notes}
          onChangeText={setNotes}
          placeholder="e.g. Separate whites or use cold water"
          placeholderTextColor="#8a9aaa"
          style={styles.notes}
          textAlignVertical="top"
        />
      </Card>

      <Card>
        <Row style={styles.summaryHead}>
          <Text style={styles.summaryTitle}>Estimated total</Text>
          <Pill tone="neutral">Payment not recorded</Pill>
        </Row>
        <View style={styles.totalLine}>
          <Text style={styles.description}>{service.name} · {quantity.toFixed(isWeightBased ? 1 : 0)} {isWeightBased ? 'kg' : 'items'} × ₱{service.price}</Text>
          <Text style={styles.summaryAmount}>{money(serviceTotal)}</Text>
        </View>
        <Text style={styles.disclaimer}>The final service total is calculated when you submit. Add-ons, discounts, and payments are not saved.</Text>
        {submissionError ? <Text accessibilityRole="alert" style={styles.errorText}>{submissionError}</Text> : null}
        <ActionButton
          disabled={isSubmitting || !selectedSlot}
          onPress={() => void confirmBooking()}>
          {isSubmitting ? 'Submitting booking...' : 'Confirm booking'}
        </ActionButton>
      </Card>
    </AppScreen>
  );
}

const styles = StyleSheet.create({
  stateCard: { alignItems: 'center', gap: 12 },
  errorText: { color: Colors.red, fontSize: 12, lineHeight: 18 },
  list: { gap: 8 },
  serviceTop: { justifyContent: 'space-between', alignItems: 'flex-start' },
  serviceName: { flex: 1, color: Colors.ink, fontSize: 13, fontWeight: '700' },
  rate: { color: Colors.primary, fontSize: 13, fontWeight: '800' },
  perUnit: { color: Colors.muted, fontSize: 11, fontWeight: '500' },
  description: { color: Colors.muted, fontSize: 11, lineHeight: 16 },
  quantityRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', paddingHorizontal: 10 },
  stepButton: { width: 44, height: 44, borderRadius: 14, alignItems: 'center', justifyContent: 'center', backgroundColor: '#eef3f7' },
  stepButtonActive: { backgroundColor: Colors.primary },
  stepText: { color: Colors.ink, fontSize: 24, fontWeight: '600', lineHeight: 27 },
  stepTextActive: { color: Colors.white },
  quantityValue: { alignItems: 'center', gap: 1 },
  quantity: { color: Colors.primaryDark, fontSize: 34, fontWeight: '800' },
  unitLabel: { color: Colors.muted, fontSize: 9, fontWeight: '800', letterSpacing: 0.8 },
  wrapRow: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  dateLabel: { color: Colors.muted, fontSize: 10, fontWeight: '600' },
  dateValue: { color: Colors.ink, fontSize: 12, fontWeight: '700', marginTop: 4 },
  selectedText: { color: Colors.primary },
  slotRow: { justifyContent: 'space-between' },
  slotText: { flex: 1, gap: 3 },
  notes: { minHeight: 82, borderWidth: 1, borderColor: Colors.border, borderRadius: 12, padding: 12, color: Colors.ink, fontSize: 12 },
  summaryHead: { justifyContent: 'space-between' },
  summaryTitle: { color: Colors.ink, fontSize: 17, fontWeight: '800' },
  totalLine: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: 8 },
  summaryAmount: { color: Colors.ink, fontSize: 12, fontWeight: '700' },
  disclaimer: { color: Colors.muted, fontSize: 10, lineHeight: 15 },
});
