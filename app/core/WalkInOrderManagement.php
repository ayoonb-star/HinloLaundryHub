<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PickupSchedule.php';

final class WalkInOrderException extends RuntimeException
{
}

final class WalkInOrderManagement
{
    private const MAX_ITEMS = 20;
    private const MAX_ORDER_TOTAL_CENTS = 9999999999;
    private const WALK_IN_SERVICE_OPTIONS = [
        'Wash Only' => ['label' => 'Wash Only', 'pricing_mode' => 'PerKilogram'],
        'Wash & Dry' => ['label' => 'Wash & Dry', 'pricing_mode' => 'PerKilogram'],
        'Wash-Dry-Fold' => ['label' => 'Wash, Dry & Fold', 'pricing_mode' => 'PerKilogram'],
        'Wash, Dry, Fold & Iron' => [
            'label' => 'Wash, Dry, Fold & Iron',
            'pricing_mode' => 'PerKilogram',
        ],
        'Dry Only' => ['label' => 'Dry Only', 'pricing_mode' => 'PerKilogram'],
        'Dry Cleaning' => ['label' => 'Dry Cleaning', 'pricing_mode' => 'PerPiece'],
        'Comforter Cleaning' => ['label' => 'Comforter Cleaning', 'pricing_mode' => 'PerPiece'],
    ];

    public static function catalog(): array
    {
        $pdo = Database::connection();

        $servicesQuery = $pdo->prepare(
            'SELECT id, name, pricing_mode
             FROM services
             WHERE is_active = ?
             ORDER BY name'
        );
        $servicesQuery->execute([1]);

        $pricesQuery = $pdo->prepare(
            'SELECT
                sp.id,
                sp.service_id,
                sp.laundry_category_id,
                sp.category_scope_id,
                sp.price,
                sp.effective_from,
                sp.is_active
             FROM service_prices AS sp
             WHERE sp.category_scope_id = 0
               AND sp.effective_from <= CURRENT_TIMESTAMP()
               AND NOT EXISTS (
                    SELECT 1
                    FROM service_prices AS newer
                    WHERE newer.service_id = sp.service_id
                      AND newer.category_scope_id = 0
                      AND newer.effective_from <= CURRENT_TIMESTAMP()
                      AND newer.effective_from > sp.effective_from
               )
             ORDER BY sp.service_id'
        );
        $pricesQuery->execute();

        $fragrancesQuery = $pdo->prepare(
            'SELECT id, name
             FROM fragrances
             WHERE is_active = ?
             ORDER BY name'
        );
        $fragrancesQuery->execute([1]);

        return [
            'services' => $servicesQuery->fetchAll(),
            'prices' => $pricesQuery->fetchAll(),
            'fragrances' => $fragrancesQuery->fetchAll(),
        ];
    }

    public static function findCustomers(string $search): array
    {
        $search = trim($search);
        if (mb_strlen($search, 'UTF-8') < 2) {
            return [];
        }

        $escapedSearch = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        $query = Database::connection()->prepare(
            'SELECT
                u.id,
                u.username,
                cp.first_name,
                cp.last_name,
                cp.phone
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.role = ?
               AND u.status = ?
               AND (
                    CONCAT_WS(\' \', cp.first_name, cp.last_name) LIKE ? ESCAPE \'!\'
                    OR u.username LIKE ? ESCAPE \'!\'
                    OR cp.phone LIKE ? ESCAPE \'!\'
               )
             ORDER BY cp.last_name, cp.first_name, u.id
             LIMIT ?'
        );
        $query->bindValue(1, 'Customer', PDO::PARAM_STR);
        $query->bindValue(2, 'Active', PDO::PARAM_STR);
        $query->bindValue(3, $escapedSearch, PDO::PARAM_STR);
        $query->bindValue(4, $escapedSearch, PDO::PARAM_STR);
        $query->bindValue(5, $escapedSearch, PDO::PARAM_STR);
        $query->bindValue(6, 30, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function findCustomer(string $customerId): ?array
    {
        $customerId = self::validateId($customerId, 'customer');
        $query = Database::connection()->prepare(
            'SELECT
                u.id,
                u.username,
                cp.first_name,
                cp.last_name,
                cp.phone
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ?
               AND u.role = ?
               AND u.status = ?
             LIMIT 1'
        );
        $query->execute([$customerId, 'Customer', 'Active']);
        $customer = $query->fetch();

        return $customer === false ? null : $customer;
    }

    public static function availableServices(array $catalog): array
    {
        $pricesByService = [];
        foreach ($catalog['prices'] as $price) {
            if ((string) $price['category_scope_id'] === '0') {
                $pricesByService[(string) $price['service_id']] = $price;
            }
        }

        $servicesByName = [];
        foreach ($catalog['services'] as $service) {
            $servicesByName[(string) $service['name']] = $service;
        }

        $availableServices = [];
        foreach (self::WALK_IN_SERVICE_OPTIONS as $databaseName => $option) {
            $service = $servicesByName[$databaseName] ?? null;
            if (
                $service === null
                || (string) $service['pricing_mode'] !== $option['pricing_mode']
            ) {
                continue;
            }

            $serviceId = (string) $service['id'];
            $price = $pricesByService[$serviceId] ?? null;
            if (
                $price === null
                || (int) $price['is_active'] !== 1
                || $price['laundry_category_id'] !== null
            ) {
                continue;
            }

            $availableServices[] = [
                'id' => $serviceId,
                'name' => $option['label'],
                'pricing_mode' => $option['pricing_mode'],
                'unit_price' => (string) $price['price'],
            ];
        }

        return $availableServices;
    }

    public static function pickupScheduleOptions(): array
    {
        $pdo = Database::connection();
        $context = PickupSchedule::currentWalkInContext($pdo);

        return [
            'windows' => PickupSchedule::activeWindows($pdo),
            'date' => $context['date'],
            'is_morning' => $context['is_morning'],
            'minimum_date' => $context['minimum_date'],
        ];
    }

    public static function createOrder(
        mixed $customerId,
        mixed $rawCustomerName,
        mixed $rawPreferredPickupDate,
        mixed $rawPreferredPickupWindowId,
        string $staffId,
        mixed $rawItems
    ): array
    {
        $customerId = self::normalizeCustomerId($customerId);
        $walkInCustomerName = $customerId === null
            ? self::normalizeCustomerName($rawCustomerName)
            : null;
        $staffId = self::validateId($staffId, 'staff');
        $items = self::normalizeItems($rawItems);
        $pdo = Database::connection();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $pdo->beginTransaction();

            try {
                self::assertActiveStaff($pdo, $staffId);
                $customer = $customerId === null
                    ? null
                    : self::lockActiveCustomer($pdo, $customerId);
                $customerName = $customer === null
                    ? $walkInCustomerName
                    : trim((string) $customer['first_name'] . ' ' . (string) $customer['last_name']);
                if ($customerName === null || $customerName === '') {
                    throw new WalkInOrderException('Enter a valid walk-in customer name.');
                }

                $transactionTimeQuery = $pdo->prepare('SELECT CURRENT_TIMESTAMP()');
                $transactionTimeQuery->execute();
                $transactionTime = (string) $transactionTimeQuery->fetchColumn();
                if ($transactionTime === '') {
                    throw new RuntimeException('The database transaction time is unavailable.');
                }
                $pickupContext = PickupSchedule::currentWalkInContext($pdo);
                $pickupSelection = PickupSchedule::validateSelection(
                    $pdo,
                    $rawPreferredPickupDate,
                    $rawPreferredPickupWindowId,
                    (string) $pickupContext['date'],
                    (string) $pickupContext['time']
                );
                if ($pickupSelection === null) {
                    throw new WalkInOrderException(
                        'Choose a pick-up date and time that follows the current walk-in schedule.'
                    );
                }
                $preferredPickupDate = $pickupSelection['date'];
                $pickupWindow = $pickupSelection['window'];

                $totalCents = 0;
                $orderItems = [];
                foreach ($items as $index => $item) {
                    $service = self::lockActiveService($pdo, $item['service_id'], $index);
                    $serviceOption = self::WALK_IN_SERVICE_OPTIONS[(string) $service['name']] ?? null;
                    if (
                        $serviceOption === null
                        || (string) $service['pricing_mode'] !== $serviceOption['pricing_mode']
                    ) {
                        throw new WalkInOrderException(
                            'Order item ' . ($index + 1) . ' has an unavailable Walk-in service.'
                        );
                    }
                    $fragrance = $item['fragrance_id'] === null
                        ? null
                        : self::lockActiveFragrance($pdo, $item['fragrance_id'], $index);

                    if (!in_array($service['pricing_mode'], ['PerKilogram', 'PerPiece'], true)) {
                        throw new WalkInOrderException(
                            'Order item ' . ($index + 1) . ' uses a pricing mode without a supported measurement.'
                        );
                    }

                    $price = self::lockCurrentPrice(
                        $pdo,
                        $item['service_id'],
                        $transactionTime,
                        $index
                    );

                    $quantity = null;
                    $weight = null;
                    if ($service['pricing_mode'] === 'PerKilogram') {
                        $weight = self::normalizeWeight($item['measure'], $index);
                        $lineTotal = self::calculateLineTotal($pdo, (string) $price['price'], $weight, true, $index);
                    } else {
                        $quantity = self::normalizeQuantity($item['measure'], $index);
                        $lineTotal = self::calculateLineTotal($pdo, (string) $price['price'], $quantity, false, $index);
                    }

                    $lineCents = self::decimalToCents($lineTotal, $index);
                    if ($totalCents > self::MAX_ORDER_TOTAL_CENTS - $lineCents) {
                        throw new WalkInOrderException('The order total exceeds the database amount limit.');
                    }
                    $totalCents += $lineCents;

                    $orderItems[] = [
                        'service_id' => (string) $service['id'],
                        'fragrance_id' => $fragrance === null ? null : (string) $fragrance['id'],
                        'service_price_id' => (string) $price['id'],
                        'service_name' => $serviceOption['label'],
                        'pricing_mode' => (string) $service['pricing_mode'],
                        'fragrance_name' => $fragrance === null ? null : (string) $fragrance['name'],
                        'quantity' => $quantity,
                        'weight' => $weight,
                        'unit_price' => (string) $price['price'],
                        'line_total' => $lineTotal,
                    ];
                }

                if ($totalCents < 1) {
                    throw new WalkInOrderException('The order total must be greater than zero.');
                }

                $dateQuery = $pdo->prepare('SELECT DATE_FORMAT(CURRENT_DATE(), ?)');
                $dateQuery->execute(['%Y%m%d']);
                $databaseDate = (string) $dateQuery->fetchColumn();
                if (preg_match('/^[0-9]{8}$/', $databaseDate) !== 1) {
                    throw new RuntimeException('The database date could not be used for order numbering.');
                }
                $orderNumber = 'WO-' . $databaseDate . '-' . strtoupper(bin2hex(random_bytes(6)));
                $totalAmount = self::centsToDecimal($totalCents);

                $insertOrder = $pdo->prepare(
                    'INSERT INTO laundry_orders
                        (
                            booking_id,
                            customer_id,
                            customer_name_snapshot,
                            created_by,
                            order_number,
                            status,
                            total_amount,
                            payment_status,
                            preferred_pickup_date,
                            preferred_pickup_slot_type_id
                        )
                     VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $insertOrder->execute([
                    $customerId,
                    $customerName,
                    $staffId,
                    $orderNumber,
                    'Received',
                    $totalAmount,
                    'Unpaid',
                    $preferredPickupDate,
                    (string) $pickupWindow['id'],
                ]);
                $orderId = (string) $pdo->lastInsertId();

                $insertItem = $pdo->prepare(
                    'INSERT INTO order_items
                        (
                            order_id,
                            service_id,
                            fragrance_id,
                            service_price_id,
                            service_name,
                            pricing_mode,
                            fragrance_name,
                            quantity,
                            weight,
                            unit_price,
                            line_total
                        )
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($orderItems as $orderItem) {
                    $insertItem->execute([
                        $orderId,
                        $orderItem['service_id'],
                        $orderItem['fragrance_id'],
                        $orderItem['service_price_id'],
                        $orderItem['service_name'],
                        $orderItem['pricing_mode'],
                        $orderItem['fragrance_name'],
                        $orderItem['quantity'],
                        $orderItem['weight'],
                        $orderItem['unit_price'],
                        $orderItem['line_total'],
                    ]);
                }

                $statusHistory = $pdo->prepare(
                    'INSERT INTO order_status_history (order_id, changed_by, status, notes)
                     VALUES (?, ?, ?, ?)'
                );
                $statusHistory->execute([
                    $orderId,
                    $staffId,
                    'Received',
                    'Walk-in order received and automatically accepted for processing.',
                ]);

                $activity = $pdo->prepare(
                    'INSERT INTO activity_logs (user_id, action, entity_type, entity_id, details)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $activity->execute([
                    $staffId,
                    'walk_in_order.created',
                    'LaundryOrder',
                    $orderId,
                    'Walk-in laundry order created and automatically accepted for processing.',
                ]);

                $pdo->commit();

                return [
                    'order_number' => $orderNumber,
                    'customer_name' => $customerName,
                    'total_amount' => $totalAmount,
                    'preferred_pickup_date' => $preferredPickupDate,
                    'preferred_pickup_slot_code' => (string) $pickupWindow['slot_code'],
                    'preferred_pickup_start_time' => (string) $pickupWindow['start_time'],
                    'preferred_pickup_end_time' => (string) $pickupWindow['end_time'],
                    'preferred_pickup_time_range' => PickupSchedule::formatWindow(
                        (string) $pickupWindow['start_time'],
                        (string) $pickupWindow['end_time']
                    ),
                ];
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($attempt < 2 && self::isOrderNumberCollision($exception)) {
                    continue;
                }

                throw $exception;
            } finally {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        }

        throw new RuntimeException('An order number could not be generated.');
    }

    private static function normalizeItems(mixed $rawItems): array
    {
        if (!is_array($rawItems)) {
            throw new WalkInOrderException('Add at least one complete order item.');
        }

        $rawItems = array_values($rawItems);
        if (count($rawItems) < 1 || count($rawItems) > self::MAX_ITEMS) {
            throw new WalkInOrderException('An order must contain between one and twenty items.');
        }

        $items = [];
        foreach ($rawItems as $index => $rawItem) {
            if (!is_array($rawItem)) {
                throw new WalkInOrderException('Order item ' . ($index + 1) . ' is invalid.');
            }

            $serviceId = self::validateId($rawItem['service_id'] ?? null, 'service', $index);
            $fragranceValue = $rawItem['fragrance_id'] ?? '';
            $fragranceId = $fragranceValue === ''
                ? null
                : self::validateId($fragranceValue, 'fragrance', $index);
            $measure = $rawItem['measure'] ?? null;
            if (!is_string($measure) || trim($measure) === '') {
                throw new WalkInOrderException('Enter a weight or quantity for order item ' . ($index + 1) . '.');
            }

            $items[] = [
                'service_id' => $serviceId,
                'fragrance_id' => $fragranceId,
                'measure' => trim($measure),
            ];
        }

        return $items;
    }

    private static function validateId(mixed $value, string $field, ?int $itemIndex = null): string
    {
        $prefix = $itemIndex === null ? '' : 'Order item ' . ($itemIndex + 1) . ': ';
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new WalkInOrderException($prefix . 'select a valid ' . $field . '.');
        }

        return $value;
    }

    private static function assertActiveStaff(PDO $pdo, string $staffId): void
    {
        $query = $pdo->prepare(
            'SELECT id
             FROM users
             WHERE id = ? AND role = ? AND status = ?
             LOCK IN SHARE MODE'
        );
        $query->execute([$staffId, 'Staff', 'Active']);
        if ($query->fetchColumn() === false) {
            throw new WalkInOrderException('Your Staff account is no longer active.');
        }
    }

    private static function normalizeCustomerId(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::validateId($value, 'customer');
    }

    private static function normalizeCustomerName(mixed $value): string
    {
        if (!is_string($value)) {
            throw new WalkInOrderException('Enter a valid walk-in customer name.');
        }

        $name = trim($value);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 201) {
            throw new WalkInOrderException('Enter a customer name of 1 to 201 characters.');
        }

        return $name;
    }

    private static function lockActiveCustomer(PDO $pdo, string $customerId): array
    {
        $query = $pdo->prepare(
            'SELECT cp.first_name, cp.last_name
             FROM users AS u
             INNER JOIN customer_profiles AS cp ON cp.user_id = u.id
             WHERE u.id = ? AND u.role = ? AND u.status = ?
             FOR UPDATE'
        );
        $query->execute([$customerId, 'Customer', 'Active']);
        $customer = $query->fetch();
        if ($customer === false) {
            throw new WalkInOrderException('Select an existing active Customer account with a customer profile.');
        }

        return $customer;
    }

    private static function lockActiveService(PDO $pdo, string $serviceId, int $itemIndex): array
    {
        $query = $pdo->prepare(
            'SELECT id, name, pricing_mode
             FROM services
             WHERE id = ? AND is_active = ?
             FOR UPDATE'
        );
        $query->execute([$serviceId, 1]);
        $service = $query->fetch();
        if ($service === false) {
            throw new WalkInOrderException('Order item ' . ($itemIndex + 1) . ' has an unavailable service.');
        }

        return $service;
    }

    private static function lockActiveFragrance(PDO $pdo, string $fragranceId, int $itemIndex): array
    {
        $query = $pdo->prepare(
            'SELECT id, name
             FROM fragrances
             WHERE id = ? AND is_active = ?
             FOR UPDATE'
        );
        $query->execute([$fragranceId, 1]);
        $fragrance = $query->fetch();
        if ($fragrance === false) {
            throw new WalkInOrderException('Order item ' . ($itemIndex + 1) . ' has an unavailable fragrance.');
        }

        return $fragrance;
    }

    private static function lockCurrentPrice(
        PDO $pdo,
        string $serviceId,
        string $transactionTime,
        int $itemIndex
    ): array {
        $query = $pdo->prepare(
            'SELECT
                id,
                laundry_category_id,
                category_scope_id,
                price,
                effective_from,
                is_active
             FROM service_prices
             WHERE service_id = ?
               AND category_scope_id = 0
               AND effective_from <= ?
             ORDER BY effective_from DESC
             LIMIT 1
             FOR UPDATE'
        );
        $query->execute([$serviceId, $transactionTime]);
        $price = $query->fetch();
        if (
            $price === false
            || (int) $price['is_active'] !== 1
            || $price['laundry_category_id'] !== null
        ) {
            throw new WalkInOrderException(
                'Order item ' . ($itemIndex + 1) . ' has no active current general price for this service.'
            );
        }

        return $price;
    }

    private static function normalizeWeight(string $value, int $itemIndex): string
    {
        if (preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/', $value, $matches) !== 1) {
            throw new WalkInOrderException(
                'Enter a positive weight with up to two decimal places for order item ' . ($itemIndex + 1) . '.'
            );
        }

        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($matches[2] ?? '', 2, '0');
        if ($whole === '0' && $fraction === '00') {
            throw new WalkInOrderException('Weight must be greater than zero for order item ' . ($itemIndex + 1) . '.');
        }

        return $whole . '.' . $fraction;
    }

    private static function normalizeQuantity(string $value, int $itemIndex): string
    {
        if (preg_match('/^[0-9]{1,10}$/', $value) !== 1) {
            throw new WalkInOrderException('Enter a whole item quantity for order item ' . ($itemIndex + 1) . '.');
        }

        $quantity = ltrim($value, '0');
        if (
            $quantity === ''
            || strlen($quantity) > 10
            || (strlen($quantity) === 10 && strcmp($quantity, '4294967295') > 0)
        ) {
            throw new WalkInOrderException(
                'Quantity must be a positive value supported by the order schema for item ' . ($itemIndex + 1) . '.'
            );
        }

        return $quantity;
    }

    private static function calculateLineTotal(
        PDO $pdo,
        string $unitPrice,
        string $measure,
        bool $weightBased,
        int $itemIndex
    ): string {
        $sql = $weightBased
            ? 'SELECT ROUND(CAST(? AS DECIMAL(10,2)) * CAST(? AS DECIMAL(10,2)), 2)'
            : 'SELECT ROUND(CAST(? AS DECIMAL(10,2)) * CAST(? AS DECIMAL(10,0)), 2)';
        $query = $pdo->prepare($sql);
        $query->execute([$unitPrice, $measure]);
        $lineTotal = $query->fetchColumn();

        if (!is_string($lineTotal)) {
            throw new WalkInOrderException('The amount for order item ' . ($itemIndex + 1) . ' could not be calculated.');
        }
        self::decimalToCents($lineTotal, $itemIndex);

        return $lineTotal;
    }

    private static function decimalToCents(string $amount, int $itemIndex): int
    {
        if (preg_match('/^([0-9]{1,8})\.([0-9]{2})$/', $amount, $matches) !== 1) {
            throw new WalkInOrderException(
                'The amount for order item ' . ($itemIndex + 1) . ' exceeds the supported order limit.'
            );
        }

        $cents = ((int) $matches[1] * 100) + (int) $matches[2];
        if ($cents < 1) {
            throw new WalkInOrderException('Each order item must have a positive total.');
        }

        return $cents;
    }

    private static function centsToDecimal(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function isOrderNumberCollision(PDOException $exception): bool
    {
        $errorInfo = $exception->errorInfo;
        return is_array($errorInfo)
            && (int) ($errorInfo[1] ?? 0) === 1062
            && strpos((string) ($errorInfo[2] ?? ''), 'uq_laundry_orders_number') !== false;
    }
}
