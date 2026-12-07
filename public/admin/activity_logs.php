<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/core/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminLayout.php';
require_once dirname(__DIR__, 2) . '/app/core/AdminActivityLogManagement.php';
require_once dirname(__DIR__, 2) . '/app/middleware/RoleMiddleware.php';

$administrator = RoleMiddleware::requireRole(['Administrator']);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('Method not allowed.');
}

$errors = [];
$filters = [
    'search' => $_GET['search'] ?? '',
    'actor' => $_GET['actor'] ?? 'all',
    'action' => $_GET['action'] ?? 'all',
    'start' => $_GET['start'] ?? '',
    'end' => $_GET['end'] ?? '',
];
foreach ($filters as $key => $value) {
    if (!is_string($value)) {
        $filters[$key] = '';
        $errors[] = 'Invalid activity log filter.';
    }
}
$requestedPage = $_GET['page'] ?? '1';
$page = is_string($requestedPage) && preg_match('/^[1-9][0-9]{0,8}$/', $requestedPage) === 1 ? (int) $requestedPage : 1;
$perPage = 25;
$actors = [];
$actions = [];
$logs = [];
$totalRows = 0;
$totalPages = 1;
$databaseUnavailable = false;
try {
    $actors = AdminActivityLogManagement::actors();
    $actions = AdminActivityLogManagement::actions();
    $totalRows = AdminActivityLogManagement::count($filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $logs = AdminActivityLogManagement::page($filters, $perPage, ($page - 1) * $perPage);
} catch (AdminActivityLogManagementException $exception) {
    http_response_code(422);
    $errors[] = $exception->getMessage();
} catch (PDOException | RuntimeException $exception) {
    error_log('Activity logs could not be loaded: ' . get_class($exception));
    http_response_code(503);
    $databaseUnavailable = true;
    $errors[] = 'Activity logs are temporarily unavailable.';
}

$pageUrl = static function (int $number) use ($filters): string {
    $parameters = array_filter($filters, static fn ($value) => $value !== '' && $value !== 'all');
    if ($number > 1) { $parameters['page'] = $number; }
    return '/admin/activity_logs.php' . ($parameters === [] ? '' : '?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
};

adminPageHeader('Activity Logs', 'activity_logs', $administrator);
?>
<?php if ($errors !== []): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach (array_unique($errors) as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<section class="admin-surface p-3 p-lg-4">
    <form class="row g-2 align-items-end mb-4" method="get" action="/admin/activity_logs.php">
        <div class="col-12 col-lg-3"><label class="form-label" for="log-search">Search</label><input class="form-control" id="log-search" name="search" type="search" maxlength="200" value="<?= e($filters['search']) ?>" placeholder="Action, description, actor"></div>
        <div class="col-6 col-lg-2"><label class="form-label" for="log-actor">Actor</label><select class="form-select" id="log-actor" name="actor"><option value="all">All users</option><?php foreach ($actors as $actor): ?><option value="<?= e($actor['id']) ?>" <?= $filters['actor'] === (string) $actor['id'] ? 'selected' : '' ?>><?= e($actor['username'] . ' (' . $actor['role'] . ')') ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-lg-2"><label class="form-label" for="log-action">Action</label><select class="form-select" id="log-action" name="action"><option value="all">All actions</option><?php foreach ($actions as $action): ?><option value="<?= e($action) ?>" <?= $filters['action'] === $action ? 'selected' : '' ?>><?= e($action) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-lg-2"><label class="form-label" for="log-start">From</label><input class="form-control" id="log-start" name="start" type="date" value="<?= e($filters['start']) ?>"></div>
        <div class="col-6 col-lg-2"><label class="form-label" for="log-end">To</label><input class="form-control" id="log-end" name="end" type="date" value="<?= e($filters['end']) ?>"></div>
        <div class="col-12 col-lg-1"><button class="btn btn-primary w-100" type="submit">Filter</button></div>
    </form>
    <p class="text-secondary"><?= e(number_format($totalRows)) ?> log record(s). Logs are read-only and newest first.</p>
    <?php if ($databaseUnavailable): ?>
        <p class="text-secondary mb-0">Log records cannot be displayed until the database is available.</p>
    <?php elseif ($logs === []): ?>
        <div class="text-center text-secondary py-5"><h2 class="h5">No activity logs found</h2><p class="mb-0">No records match the selected filters.</p></div>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-striped align-middle">
            <thead><tr><th>Date and time</th><th>Actor</th><th>Action</th><th>Description</th><th>Related record</th></tr></thead>
            <tbody>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><?= e($log['created_at']) ?></td>
                    <td><?= e($log['username'] === null ? 'Deleted or system user' : $log['username'] . ' (' . $log['role'] . ')') ?></td>
                    <td><?= e($log['action']) ?></td>
                    <td><?= e($log['details'] ?? 'No description') ?></td>
                    <td><?= e(trim((string) $log['entity_type'] . ($log['entity_id'] === null ? '' : ' #' . $log['entity_id'])) ?: '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($totalPages > 1): ?><nav aria-label="Activity log pages"><ul class="pagination mb-0"><?php for ($number = 1; $number <= $totalPages; $number++): ?><li class="page-item <?= $number === $page ? 'active' : '' ?>"><a class="page-link" href="<?= e($pageUrl($number)) ?>"><?= e($number) ?></a></li><?php endfor; ?></ul></nav><?php endif; ?>
    <?php endif; ?>
</section>
<?php adminPageFooter(); ?>
