<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AdminAuditLog.php';
require_once dirname(__DIR__) . '/helpers/validation.php';

class AdminCatalogManagementException extends RuntimeException
{
}

final class AdminCatalogManagement
{
    private const ENTITIES = [
        'services' => ['table' => 'services', 'type' => 'Service'],
        'categories' => ['table' => 'laundry_categories', 'type' => 'LaundryCategory'],
        'fragrances' => ['table' => 'fragrances', 'type' => 'Fragrance'],
    ];

    public static function count(string $entity, string $search, string $active): int
    {
        $config = self::entityConfig($entity);
        $where = self::entityWhere($entity, $search, $active);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ' . $config['table'] . ' AS item WHERE ' . $where['sql']
        );
        $query->execute($where['parameters']);

        return (int) $query->fetchColumn();
    }

    public static function page(string $entity, string $search, string $active, int $limit, int $offset): array
    {
        $config = self::entityConfig($entity);
        self::validatePage($limit, $offset);
        $where = self::entityWhere($entity, $search, $active);

        if ($entity === 'services') {
            $select = 'SELECT item.id, item.name, item.description, item.is_active, item.created_at,
                              item.pricing_mode, prices.price_summary
                       FROM services AS item
                       LEFT JOIN (
                           SELECT current_price.service_id,
                                  GROUP_CONCAT(
                                      CONCAT(current_price.scope_name, \': \', current_price.price)
                                      ORDER BY current_price.category_scope_id SEPARATOR \' | \'
                                  ) AS price_summary
                           FROM (
                               SELECT p.service_id, p.category_scope_id, p.price,
                                      CASE WHEN p.category_scope_id = 0 THEN \'General\' ELSE c.name END AS scope_name
                               FROM service_prices AS p
                               LEFT JOIN laundry_categories AS c ON c.id = p.laundry_category_id
                               WHERE p.is_active = 1 AND p.effective_from <= CURRENT_TIMESTAMP
                                 AND NOT EXISTS (
                                     SELECT 1 FROM service_prices AS newer
                                     WHERE newer.service_id = p.service_id
                                       AND newer.category_scope_id = p.category_scope_id
                                       AND newer.is_active = 1
                                       AND newer.effective_from <= CURRENT_TIMESTAMP
                                       AND (newer.effective_from > p.effective_from
                                            OR (newer.effective_from = p.effective_from AND newer.id > p.id))
                                 )
                           ) AS current_price
                           GROUP BY current_price.service_id
                       ) AS prices ON prices.service_id = item.id
                       WHERE ' . $where['sql'] . '
                       ORDER BY item.name, item.id
                       LIMIT ? OFFSET ?';
        } elseif ($entity === 'categories') {
            $select = 'SELECT item.id, item.name, item.description, item.is_active, item.created_at,
                              GROUP_CONCAT(
                                  DISTINCT CONCAT(s.name, \': \', applicable.price, \' (\', s.pricing_mode, \')\')
                                  ORDER BY s.name SEPARATOR \' | \'
                              ) AS related_services
                       FROM laundry_categories AS item
                       LEFT JOIN services AS s ON s.is_active = 1
                       LEFT JOIN service_prices AS applicable ON applicable.id = (
                           SELECT p.id
                           FROM service_prices AS p
                           WHERE p.service_id = s.id
                             AND p.category_scope_id IN (0, item.id)
                             AND p.is_active = 1
                             AND p.effective_from <= CURRENT_TIMESTAMP
                           ORDER BY (p.category_scope_id = item.id) DESC, p.effective_from DESC, p.id DESC
                           LIMIT 1
                       )
                       WHERE ' . $where['sql'] . '
                       GROUP BY item.id, item.name, item.description, item.is_active, item.created_at
                       ORDER BY item.name, item.id
                       LIMIT ? OFFSET ?';
        } else {
            $select = 'SELECT item.id, item.name, item.description, item.is_active, item.created_at
                       FROM ' . $config['table'] . ' AS item
                       WHERE ' . $where['sql'] . '
                       ORDER BY item.name, item.id
                       LIMIT ? OFFSET ?';
        }

        $query = Database::connection()->prepare($select);
        foreach ($where['parameters'] as $index => $parameter) {
            $query->bindValue($index + 1, $parameter, PDO::PARAM_STR);
        }
        $query->bindValue(count($where['parameters']) + 1, $limit, PDO::PARAM_INT);
        $query->bindValue(count($where['parameters']) + 2, $offset, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function saveEntity(
        string $entity,
        mixed $rawId,
        mixed $rawName,
        mixed $rawDescription,
        mixed $rawPricingMode,
        string $administratorId
    ): bool {
        $config = self::entityConfig($entity);
        $id = $rawId === null || $rawId === '' ? null : self::validateId($rawId);
        $name = self::validateText($rawName, 100, 'Name', false);
        $description = self::validateText($rawDescription, 255, 'Description', true);
        $pricingMode = null;
        if ($entity === 'services') {
            if (!is_string($rawPricingMode) || !in_array($rawPricingMode, ['PerKilogram', 'PerPiece', 'Flat'], true)) {
                throw new AdminCatalogManagementException('Select a supported service pricing mode.');
            }
            $pricingMode = $rawPricingMode;
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            if ($id === null) {
                if ($entity === 'services') {
                    $query = $pdo->prepare(
                        'INSERT INTO services (name, description, pricing_mode) VALUES (?, ?, ?)'
                    );
                    $query->execute([$name, $description, $pricingMode]);
                } else {
                    $query = $pdo->prepare(
                        'INSERT INTO ' . $config['table'] . ' (name, description) VALUES (?, ?)'
                    );
                    $query->execute([$name, $description]);
                }
                $id = $pdo->lastInsertId();
                if (!is_string($id) || $id === '' || $id === '0') {
                    throw new RuntimeException('The catalog record ID could not be determined.');
                }
                AdminAuditLog::record(
                    $pdo,
                    $administratorId,
                    strtolower($config['type']) . '.created',
                    $config['type'],
                    $id,
                    $config['type'] . ' created.'
                );
            } else {
                $current = self::lockEntity($pdo, $entity, $id);
                $modeChanged = $entity === 'services' && $current['pricing_mode'] !== $pricingMode;
                $changed = $current['name'] !== $name
                    || $current['description'] !== $description
                    || $modeChanged;
                if (!$changed) {
                    $pdo->commit();
                    return false;
                }

                if ($entity === 'services') {
                    $query = $pdo->prepare(
                        'UPDATE services SET name = ?, description = ?, pricing_mode = ? WHERE id = ?'
                    );
                    $query->execute([$name, $description, $pricingMode, $id]);
                } else {
                    $query = $pdo->prepare(
                        'UPDATE ' . $config['table'] . ' SET name = ?, description = ? WHERE id = ?'
                    );
                    $query->execute([$name, $description, $id]);
                }
                if ($query->rowCount() !== 1) {
                    throw new AdminCatalogManagementException('Catalog record could not be updated.');
                }
                AdminAuditLog::record(
                    $pdo,
                    $administratorId,
                    strtolower($config['type']) . '.updated',
                    $config['type'],
                    $id,
                    $config['type'] . ' details updated.'
                );
            }
            $pdo->commit();

            return true;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function setEntityActive(
        string $entity,
        mixed $rawId,
        mixed $rawActive,
        string $administratorId
    ): void {
        $config = self::entityConfig($entity);
        $id = self::validateId($rawId);
        if (!is_string($rawActive) || !in_array($rawActive, ['0', '1'], true)) {
            throw new AdminCatalogManagementException('Select a valid availability state.');
        }
        $active = (int) $rawActive;
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $current = self::lockEntity($pdo, $entity, $id);
            if ((int) $current['is_active'] === $active) {
                throw new AdminCatalogManagementException('The catalog availability has already changed.');
            }

            $query = $pdo->prepare(
                'UPDATE ' . $config['table'] . ' SET is_active = ? WHERE id = ?'
            );
            $query->execute([$active, $id]);
            if ($query->rowCount() !== 1) {
                throw new AdminCatalogManagementException('Catalog availability could not be changed.');
            }
            AdminAuditLog::record(
                $pdo,
                $administratorId,
                strtolower($config['type']) . ($active === 1 ? '.activated' : '.deactivated'),
                $config['type'],
                $id,
                $config['type'] . ' availability changed to ' . ($active === 1 ? 'active.' : 'inactive.')
            );
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function activeServices(): array
    {
        return Database::connection()->query(
            'SELECT id, name, pricing_mode FROM services WHERE is_active = 1 ORDER BY name, id'
        )->fetchAll();
    }

    public static function activeCategories(): array
    {
        return Database::connection()->query(
            'SELECT id, name FROM laundry_categories WHERE is_active = 1 ORDER BY name, id'
        )->fetchAll();
    }

    public static function priceCount(string $search, string $scope, string $active): int
    {
        $where = self::priceWhere($search, $scope, $active);
        $query = Database::connection()->prepare(
            'SELECT COUNT(*)
             FROM service_prices AS p
             INNER JOIN services AS s ON s.id = p.service_id
             LEFT JOIN laundry_categories AS c ON c.id = p.laundry_category_id
             WHERE ' . $where['sql']
        );
        $query->execute($where['parameters']);

        return (int) $query->fetchColumn();
    }

    public static function pricePage(string $search, string $scope, string $active, int $limit, int $offset): array
    {
        self::validatePage($limit, $offset);
        $where = self::priceWhere($search, $scope, $active);
        $query = Database::connection()->prepare(
            'SELECT p.id, p.service_id, p.laundry_category_id, p.category_scope_id,
                    p.price, p.effective_from, p.is_active,
                    s.name AS service_name, s.pricing_mode,
                    c.name AS category_name
             FROM service_prices AS p
             INNER JOIN services AS s ON s.id = p.service_id
             LEFT JOIN laundry_categories AS c ON c.id = p.laundry_category_id
             WHERE ' . $where['sql'] . '
             ORDER BY p.effective_from DESC, p.id DESC
             LIMIT ? OFFSET ?'
        );
        foreach ($where['parameters'] as $index => $parameter) {
            $query->bindValue($index + 1, $parameter, PDO::PARAM_STR);
        }
        $query->bindValue(count($where['parameters']) + 1, $limit, PDO::PARAM_INT);
        $query->bindValue(count($where['parameters']) + 2, $offset, PDO::PARAM_INT);
        $query->execute();

        return $query->fetchAll();
    }

    public static function validatePrice(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,2}))?$/', trim($value), $matches) !== 1) {
            throw new AdminCatalogManagementException('Enter a price with up to 8 whole digits and 2 decimal places.');
        }
        $whole = ltrim($matches[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = str_pad($matches[2] ?? '', 2, '0');
        if ($whole === '0' && $fraction === '00') {
            throw new AdminCatalogManagementException('Price must be greater than zero.');
        }

        return $whole . '.' . $fraction;
    }

    public static function validateEffectiveFrom(mixed $value): string
    {
        if (!is_string($value)) {
            throw new AdminCatalogManagementException('Enter a valid effective date and time.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        $dateErrors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i') !== $value
        ) {
            throw new AdminCatalogManagementException('Enter a valid effective date and time.');
        }

        return $date->format('Y-m-d H:i:s');
    }

    public static function addPrice(
        mixed $rawServiceId,
        mixed $rawCategoryId,
        mixed $rawPrice,
        mixed $rawEffectiveFrom,
        string $administratorId
    ): void {
        $serviceId = self::validateId($rawServiceId);
        $categoryId = $rawCategoryId === '' || $rawCategoryId === null
            ? null
            : self::validateId($rawCategoryId);
        $price = self::validatePrice($rawPrice);
        $effectiveFrom = self::validateEffectiveFrom($rawEffectiveFrom);
        $scopeId = $categoryId ?? '0';

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $service = $pdo->prepare('SELECT id FROM services WHERE id = ? AND is_active = 1 FOR UPDATE');
            $service->execute([$serviceId]);
            if ($service->fetchColumn() === false) {
                throw new AdminCatalogManagementException('Select an active service.');
            }
            if ($categoryId !== null) {
                $category = $pdo->prepare(
                    'SELECT id FROM laundry_categories WHERE id = ? AND is_active = 1 FOR UPDATE'
                );
                $category->execute([$categoryId]);
                if ($category->fetchColumn() === false) {
                    throw new AdminCatalogManagementException('Select an active laundry category.');
                }
            }

            $duplicate = $pdo->prepare(
                'SELECT 1 FROM service_prices
                 WHERE service_id = ? AND category_scope_id = ? AND effective_from = ?
                 LIMIT 1'
            );
            $duplicate->execute([$serviceId, $scopeId, $effectiveFrom]);
            if ($duplicate->fetchColumn() !== false) {
                throw new AdminCatalogManagementException('A price already exists for this service, scope, and effective date.');
            }

            $insert = $pdo->prepare(
                'INSERT INTO service_prices
                    (service_id, laundry_category_id, category_scope_id, price, effective_from)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([$serviceId, $categoryId, $scopeId, $price, $effectiveFrom]);
            $priceId = $pdo->lastInsertId();
            if (!is_string($priceId) || $priceId === '' || $priceId === '0') {
                throw new RuntimeException('The service price ID could not be determined.');
            }
            AdminAuditLog::record(
                $pdo,
                $administratorId,
                'service_price.created',
                'ServicePrice',
                $priceId,
                'Service price created with effective date ' . $effectiveFrom . '.'
            );
            $pdo->commit();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public static function updatePrice(
        mixed $rawId,
        mixed $rawPrice,
        mixed $rawActive,
        string $administratorId
    ): bool {
        $id = self::validateId($rawId);
        $price = self::validatePrice($rawPrice);
        if (!is_string($rawActive) || !in_array($rawActive, ['0', '1'], true)) {
            throw new AdminCatalogManagementException('Select a valid pricing state.');
        }
        $active = (int) $rawActive;
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $query = $pdo->prepare(
                'SELECT price, is_active, laundry_category_id, category_scope_id
                 FROM service_prices
                 WHERE id = ?
                 FOR UPDATE'
            );
            $query->execute([$id]);
            $current = $query->fetch();
            if ($current === false) {
                throw new AdminCatalogManagementException('Service price not found.');
            }
            $expectedScopeId = (string) ($current['laundry_category_id'] ?? '0');
            if (
                (string) $current['price'] === $price
                && (int) $current['is_active'] === $active
                && (string) $current['category_scope_id'] === $expectedScopeId
            ) {
                $pdo->commit();
                return false;
            }

            $update = $pdo->prepare(
                'UPDATE service_prices
                 SET price = ?, is_active = ?, category_scope_id = COALESCE(laundry_category_id, 0)
                 WHERE id = ?'
            );
            $update->execute([$price, $active, $id]);
            if ($update->rowCount() !== 1) {
                throw new AdminCatalogManagementException('Service price could not be updated.');
            }
            AdminAuditLog::record(
                $pdo,
                $administratorId,
                'service_price.updated',
                'ServicePrice',
                $id,
                'Service price or availability updated; order price snapshots were not changed.'
            );
            $pdo->commit();

            return true;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private static function entityConfig(string $entity): array
    {
        if (!isset(self::ENTITIES[$entity])) {
            throw new AdminCatalogManagementException('Select a valid catalog module.');
        }

        return self::ENTITIES[$entity];
    }

    private static function entityWhere(string $entity, string $search, string $active): array
    {
        self::entityConfig($entity);
        if (!in_array($active, ['all', 'active', 'inactive'], true)) {
            throw new AdminCatalogManagementException('Select a valid availability filter.');
        }
        $pattern = self::searchPattern($search);
        $sql = '(item.name LIKE ? ESCAPE \'!\' OR item.description LIKE ? ESCAPE \'!\')';
        $parameters = [$pattern, $pattern];
        if ($active === 'active') {
            $sql .= ' AND item.is_active = 1';
        } elseif ($active === 'inactive') {
            $sql .= ' AND item.is_active = 0';
        }

        return ['sql' => $sql, 'parameters' => $parameters];
    }

    private static function priceWhere(string $search, string $scope, string $active): array
    {
        if (!in_array($scope, ['all', 'general', 'category'], true)
            || !in_array($active, ['all', 'active', 'inactive'], true)) {
            throw new AdminCatalogManagementException('Select valid pricing filters.');
        }
        $pattern = self::searchPattern($search);
        $sql = '(s.name LIKE ? ESCAPE \'!\' OR c.name LIKE ? ESCAPE \'!\')';
        $parameters = [$pattern, $pattern];
        if ($scope === 'general') {
            $sql .= ' AND p.laundry_category_id IS NULL';
        } elseif ($scope === 'category') {
            $sql .= ' AND p.laundry_category_id IS NOT NULL';
        }
        if ($active === 'active') {
            $sql .= ' AND p.is_active = 1';
        } elseif ($active === 'inactive') {
            $sql .= ' AND p.is_active = 0';
        }

        return ['sql' => $sql, 'parameters' => $parameters];
    }

    private static function lockEntity(PDO $pdo, string $entity, string $id): array
    {
        $config = self::entityConfig($entity);
        $mode = $entity === 'services' ? ', pricing_mode' : '';
        $query = $pdo->prepare(
            'SELECT id, name, description, is_active' . $mode . '
             FROM ' . $config['table'] . ' WHERE id = ? FOR UPDATE'
        );
        $query->execute([$id]);
        $record = $query->fetch();
        if ($record === false) {
            throw new AdminCatalogManagementException('Catalog record not found.');
        }

        return $record;
    }

    private static function validateId(mixed $value): string
    {
        if (
            !is_string($value)
            || preg_match('/^[1-9][0-9]{0,19}$/', $value) !== 1
            || (strlen($value) === 20 && strcmp($value, '18446744073709551615') > 0)
        ) {
            throw new AdminCatalogManagementException('Select a valid record.');
        }

        return $value;
    }

    private static function validateText(mixed $value, int $maximum, string $label, bool $optional): ?string
    {
        if (!is_string($value)) {
            throw new AdminCatalogManagementException('Enter a valid ' . strtolower($label) . '.');
        }
        $text = trim($value);
        if ($text === '' && $optional) {
            return null;
        }
        if (
            !isValidLength($text, 1, $maximum)
            || preg_match('/[\x00-\x1F\x7F]/', $text) === 1
        ) {
            throw new AdminCatalogManagementException($label . ' must be no more than ' . $maximum . ' characters.');
        }

        return $text;
    }

    private static function searchPattern(string $search): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    }

    private static function validatePage(int $limit, int $offset): void
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new AdminCatalogManagementException('Select a valid results page.');
        }
    }
}
