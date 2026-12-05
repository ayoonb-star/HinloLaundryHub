import { router, useFocusEffect } from 'expo-router';
import { useCallback, useRef, useState } from 'react';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';

import { ActionButton, AppScreen, Card, Colors, PageHeader, Pill, Row, SectionTitle, money } from '@/components/laundry-ui';
import { getApiErrorMessage } from '@/services/api-client';
import { getCustomerOrders, getOrderStatusLabel } from '@/services/laundry-api';
import type { CustomerOrder } from '@/services/laundry-api';

const STAGES = ['Booked', 'Received', 'Washing', 'Drying', 'Folding', 'Ready', 'Picked up'];

function formatTime(value: string) {
  const [hourText, minute] = value.split(':');
  const hour = Number(hourText);
  return `${hour % 12 || 12}:${minute} ${hour < 12 ? 'AM' : 'PM'}`;
}

function formatDate(value: string) {
  const [year, month, day] = value.split('-').map(Number);
  return new Date(year, month - 1, day).toLocaleDateString('en-PH', {
    month: 'short',
    day: 'numeric',
  });
}

export default function OrdersScreen() {
  const [orders, setOrders] = useState<CustomerOrder[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const reloadOrders = useRef<() => void>(() => {});

  useFocusEffect(useCallback(() => {
    let active = true;
    const loadOrders = () => {
      setIsLoading(true);
      setLoadError(null);
      getCustomerOrders()
        .then((result) => {
          if (active) setOrders(result);
        })
        .catch((error: unknown) => {
          if (active) setLoadError(getApiErrorMessage(error));
        })
        .finally(() => {
          if (active) setIsLoading(false);
        });
    };
    reloadOrders.current = loadOrders;
    loadOrders();
    return () => {
      active = false;
      reloadOrders.current = () => {};
    };
  }, []));

  if (isLoading) {
    return (
      <AppScreen>
        <PageHeader eyebrow="My laundry" title="My orders" detail="Follow every step from drop-off to pickup." />
        <Card style={styles.stateCard}>
          <ActivityIndicator color={Colors.primary} />
          <Text style={styles.emptyText}>Loading your orders...</Text>
        </Card>
      </AppScreen>
    );
  }

  if (loadError) {
    return (
      <AppScreen>
        <PageHeader eyebrow="My laundry" title="My orders" detail="Follow every step from drop-off to pickup." />
        <Card style={styles.stateCard}>
          <Text accessibilityRole="alert" style={styles.errorText}>{loadError}</Text>
          <ActionButton onPress={() => reloadOrders.current()}>Try again</ActionButton>
        </Card>
      </AppScreen>
    );
  }

  if (orders.length === 0) {
    return (
      <AppScreen>
        <PageHeader eyebrow="My laundry" title="My orders" detail="Follow every step from drop-off to pickup." />
        <Card>
          <Text style={styles.emptyIcon}>◌</Text>
          <Text style={styles.emptyTitle}>No bookings yet</Text>
          <Text style={styles.emptyText}>Choose a service and a drop-off time to create your first order.</Text>
          <ActionButton onPress={() => router.navigate('/')}>Book a laundry service</ActionButton>
        </Card>
      </AppScreen>
    );
  }

  return (
    <AppScreen>
      <PageHeader eyebrow="Order tracking" title="My orders" detail="Your laundry journey, updated by the branch team." />
      {orders.map((order) => {
        const statusLabel = getOrderStatusLabel(order.status);
        const currentStage = STAGES.indexOf(statusLabel);
        const isComplete = order.status === 'Completed';
        const isCancelled = order.status === 'Cancelled';
        const isReady = order.status === 'Ready for Claim';
        const quantity = order.actualQuantity ?? order.estimatedQuantity;
        const isWeightBased = order.pricingType === 'per_kilo';
        const slot = `${formatTime(order.startTime)} - ${formatTime(order.endTime)}`;
        const statusTone = isCancelled ? 'red' : isComplete || isReady ? 'green' : 'amber';

        return (
          <View key={order.orderNo} style={styles.orderGroup}>
            <Card style={styles.orderHero}>
              <Row style={styles.orderTitle}>
                <View style={styles.orderTitleText}>
                  <Text style={styles.reference}>#{order.orderNo}</Text>
                  <Text style={styles.address}>Impalambong Main Branch</Text>
                </View>
                <Pill tone={statusTone}>{statusLabel.toUpperCase()}</Pill>
              </Row>
              <View style={styles.washStatus}>
                <Text style={styles.washStatusLabel}>
                  {isCancelled ? 'Order cancelled' : isComplete ? 'Order completed' : `Current status: ${statusLabel}`}
                </Text>
                <Text style={styles.washStatusText}>
                  {order.serviceName} · Drop-off {formatDate(order.slotDate)}, {slot}
                </Text>
              </View>
              {!isCancelled ? (
                <>
                  <View style={styles.progressTrack}>
                    <View style={[styles.progressFill, { width: `${(currentStage / (STAGES.length - 1)) * 100}%` }]} />
                  </View>
                  <Text style={styles.progressCaption}>Step {currentStage + 1} of {STAGES.length}</Text>
                </>
              ) : null}
            </Card>

            {!isCancelled ? (
              <Card>
                <SectionTitle title="Laundry journey" detail="Your order moves through these care steps" />
                <View style={styles.timeline}>
                  {STAGES.map((stage, index) => {
                    const done = index < currentStage;
                    const active = index === currentStage;
                    return (
                      <View key={stage} style={styles.stage}>
                        <View style={[styles.stageDot, done && styles.stageDone, active && styles.stageActive]}>
                          <Text style={[styles.stageNumber, (done || active) && styles.stageNumberActive]}>{done ? '✓' : index + 1}</Text>
                        </View>
                        <View style={styles.stageCopy}>
                          <Text style={[styles.stageTitle, active && styles.activeText]}>{stage}</Text>
                          <Text style={styles.stageDetail}>
                            {stage === 'Booked' ? `Drop-off scheduled for ${formatDate(order.slotDate)}` :
                              stage === 'Received' ? 'Team verifies your items and records the weight' :
                                stage === 'Washing' ? 'Care cycle started at the branch' :
                                  stage === 'Folding' ? 'Care team is ironing and folding your items' :
                                    stage === 'Ready' ? 'Your order is ready for collection' :
                                      stage === 'Picked up' ? 'Order completed' : 'Care team is preparing your items'}
                          </Text>
                        </View>
                        {active ? <Pill tone="blue">NOW</Pill> : null}
                      </View>
                    );
                  })}
                </View>
              </Card>
            ) : null}

            <Card>
              <SectionTitle title="Order details" detail="Use this booking reference when speaking with branch staff." />
              <View style={styles.claimBox}>
                <Text style={styles.claimLabel}>BOOKING REFERENCE</Text>
                <Text selectable style={styles.claimCode}>{order.orderNo}</Text>
              </View>
              <View style={styles.ticketLine}>
                <Text style={styles.ticketLabel}>Service</Text>
                <Text style={styles.ticketValue}>{order.serviceName}</Text>
              </View>
              <View style={styles.ticketLine}>
                <Text style={styles.ticketLabel}>Load</Text>
                <Text style={styles.ticketValue}>
                  {quantity.toFixed(isWeightBased ? 1 : 0)} {isWeightBased ? 'kg' : 'items'}
                  {order.actualQuantity === null ? ' (estimated)' : ' (verified)'}
                </Text>
              </View>
              <View style={styles.ticketLine}>
                <Text style={styles.ticketLabel}>{order.actualQuantity === null ? 'Estimated service total' : 'Service total'}</Text>
                <Text style={styles.ticketAmount}>{money(order.totalPrice)}</Text>
              </View>
              <Text style={styles.paymentNote}>Payment status is not recorded in LabadaHub.</Text>
              {order.notes ? <Text style={styles.notes}>Wash notes: {order.notes}</Text> : null}
            </Card>
          </View>
        );
      })}
    </AppScreen>
  );
}

const styles = StyleSheet.create({
  orderGroup: { gap: 16 },
  stateCard: { alignItems: 'center', gap: 12 },
  errorText: { color: Colors.red, fontSize: 12, lineHeight: 18 },
  orderHero: { backgroundColor: '#f5fbff' },
  orderTitle: { justifyContent: 'space-between', alignItems: 'flex-start' },
  orderTitleText: { flex: 1, gap: 4 },
  reference: { color: Colors.primaryDark, fontSize: 21, fontWeight: '800' },
  address: { color: Colors.muted, fontSize: 11 },
  washStatus: { backgroundColor: Colors.paleAmber, borderRadius: 13, padding: 12, gap: 4 },
  washStatusLabel: { color: Colors.amber, fontSize: 13, fontWeight: '700' },
  washStatusText: { color: '#77521b', fontSize: 11, lineHeight: 16 },
  progressTrack: { height: 7, borderRadius: 6, backgroundColor: '#dce9f0', overflow: 'hidden' },
  progressFill: { height: '100%', borderRadius: 6, backgroundColor: Colors.primary },
  progressCaption: { textAlign: 'right', color: Colors.muted, fontSize: 10 },
  timeline: { gap: 0 },
  stage: { flexDirection: 'row', alignItems: 'flex-start', gap: 10, paddingVertical: 9 },
  stageDot: { width: 25, height: 25, borderRadius: 13, borderWidth: 1, borderColor: Colors.border, alignItems: 'center', justifyContent: 'center', backgroundColor: Colors.white },
  stageDone: { backgroundColor: Colors.paleGreen, borderColor: '#b7e5cd' },
  stageActive: { backgroundColor: Colors.primary, borderColor: Colors.primary },
  stageNumber: { color: Colors.muted, fontSize: 10, fontWeight: '700' },
  stageNumberActive: { color: Colors.white },
  stageCopy: { flex: 1, gap: 3 },
  stageTitle: { color: Colors.ink, fontSize: 12, fontWeight: '600' },
  activeText: { color: Colors.primary, fontWeight: '800' },
  stageDetail: { color: Colors.muted, fontSize: 10, lineHeight: 14 },
  claimBox: { alignItems: 'center', justifyContent: 'center', backgroundColor: '#f2f8fc', borderWidth: 1, borderColor: '#dbeaf3', borderRadius: 15, padding: 18, gap: 6 },
  claimLabel: { color: Colors.muted, fontSize: 9, fontWeight: '800', letterSpacing: 1 },
  claimCode: { color: Colors.primaryDark, fontSize: 25, fontWeight: '800', letterSpacing: 1.2 },
  ticketLine: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: 12, paddingVertical: 4 },
  ticketLabel: { color: Colors.muted, fontSize: 11 },
  ticketValue: { flex: 1, color: Colors.ink, fontSize: 11, fontWeight: '600', textAlign: 'right' },
  ticketAmount: { color: Colors.primary, fontSize: 15, fontWeight: '800' },
  paymentNote: { color: Colors.muted, fontSize: 10, lineHeight: 15 },
  notes: { color: Colors.muted, borderTopWidth: 1, borderTopColor: Colors.border, paddingTop: 10, fontSize: 11, lineHeight: 16 },
  emptyIcon: { alignSelf: 'center', color: Colors.primary, fontSize: 42, fontWeight: '300' },
  emptyTitle: { color: Colors.ink, fontSize: 18, fontWeight: '800', textAlign: 'center' },
  emptyText: { color: Colors.muted, textAlign: 'center', fontSize: 12, lineHeight: 18 },
});
