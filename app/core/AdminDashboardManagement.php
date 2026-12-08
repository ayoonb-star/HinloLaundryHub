<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/PickupSchedule.php';

final class AdminDashboardManagement
{
    public static function summary(): array
    {
        $query = Database::connection()->query(
            "SELECT
                (SELECT COUNT(*) FROM users WHERE role = 'Customer') AS total_customers,
                (SELECT COUNT(*) FROM users WHERE role = 'Staff') AS total_staff,
                (SELECT COUNT(*) FROM bookings) AS total_bookings,
                (SELECT COUNT(*) FROM bookings WHERE status = 'Pending') AS pending_bookings,
                (SELECT COUNT(*) FROM laundry_orders) AS total_orders,
                (SELECT COUNT(*) FROM laundry_orders WHERE status IN ('Washing', 'Drying', 'Folding', 'Dry Cleaning', 'Comforter Cleaning')) AS processing_orders,
                (SELECT COUNT(*) FROM laundry_orders WHERE status = 'Ready for Pick-Up') AS ready_orders,
                (SELECT COUNT(*) FROM payments) AS total_payments,
                (
                    SELECT COALESCE(SUM(p.amount), 0.00)
                    FROM payments AS p
                    INNER JOIN laundry_orders AS o ON o.id = p.order_id
                    WHERE p.paid_at >= CURRENT_DATE()
                      AND p.paid_at < DATE_ADD(CURRENT_DATE(), INTERVAL 1 DAY)
                      AND o.status <> 'Cancelled'
                      AND o.payment_status <> 'Refunded'
                ) AS revenue_today,
                (
                    SELECT COALESCE(SUM(GREATEST(o.total_amount - COALESCE(paid.total_paid, 0.00), 0.00)), 0.00)
                    FROM laundry_orders AS o
                    LEFT JOIN (
                        SELECT order_id, SUM(amount) AS total_paid
                        FROM payments
                        GROUP BY order_id
                    ) AS paid ON paid.order_id = o.id
                    WHERE o.status <> 'Cancelled'
                      AND o.payment_status NOT IN ('Paid', 'Refunded')
                ) AS outstanding_balance"
        );
        $summary = $query->fetch();
        if ($summary === false) {
            throw new RuntimeException('Dashboard statistics could not be loaded.');
        }

        return $summary;
    }

    public static function recentBookings(int $limit = 5): array
    {
        $query = Database::connection()->prepare(
            'SELECT b.id, b.booking_number, b.status, b.created_at,
                    u.username, cp.first_name, cp.last_name,
                   bs.slot_date, bst.start_time, bst.end_time
             FROM bookings AS b
             INNER JOIN users AS u ON u.id = b.customer_id
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             INNER JOIN booking_slots AS bs ON bs.id = b.booking_slot_id
             INNER JOIN booking_slot_types AS bst ON bst.id = bs.slot_type_id
             ORDER BY b.created_at DESC, b.id DESC
             LIMIT ?'
        );
        $query->bindValue(1, $limit, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function recentOrders(int $limit = 5): array
    {
        $query = Database::connection()->prepare(
            'SELECT o.id, o.customer_id, o.order_number, o.status, o.total_amount, o.received_at,
                    u.username, cp.first_name, cp.last_name
             FROM laundry_orders AS o
             LEFT JOIN users AS u ON u.id = o.customer_id
             LEFT JOIN customer_profiles AS cp ON cp.user_id = u.id
             ORDER BY o.received_at DESC, o.id DESC
             LIMIT ?'
        );
        $query->bindValue(1, $limit, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function recentPayments(int $limit = 5): array
    {
        $query = Database::connection()->prepare(
            'SELECT p.id, p.payment_number, p.amount, p.payment_method, p.paid_at,
                    o.order_number, u.username AS recorded_by
             FROM payments AS p
             INNER JOIN laundry_orders AS o ON o.id = p.order_id
             LEFT JOIN users AS u ON u.id = p.recorded_by
             ORDER BY p.paid_at DESC, p.id DESC
             LIMIT ?'
        );
        $query->bindValue(1, $limit, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }
}
