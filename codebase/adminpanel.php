<?php
declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

if (empty($_SESSION['email'])) {
    header('Location: login.php');
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function pop_flash(): ?array
{
    if (!isset($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function open_database_connection(): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $host = getenv('DB_HOST') ?: 'localhost';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASS') ?: 'YOUR_DB_PASSWORD';
    $name = getenv('DB_NAME') ?: 'users';
    $port = (int) (getenv('DB_PORT') ?: 3306);

    $conn = new mysqli($host, $user, $pass, $name, $port);
    $conn->set_charset('utf8mb4');
    return $conn;
}

function handle_delete_user(mysqli $conn): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        set_flash('danger', 'Security check failed. Please reload and try again.');
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit();
    }

    $userId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId <= 0) {
        set_flash('warning', 'Invalid user ID supplied.');
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
        exit();
    }

    $stmt = $conn->prepare('DELETE FROM userdata WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    if ($affected > 0) {
        set_flash('success', "Removed user record #{$userId}.");
    } else {
        set_flash('warning', "User record #{$userId} was not found.");
    }

    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit();
}

$allowedSorts = [
    'id' => 'id',
    'username' => 'username',
    'email' => 'email',
];

$sortKey = isset($_GET['sort']) && is_string($_GET['sort']) ? $_GET['sort'] : 'id';
$sortColumn = $allowedSorts[$sortKey] ?? 'id';

$directionParam = isset($_GET['dir']) && is_string($_GET['dir']) ? strtolower($_GET['dir']) : 'asc';
$sortDirection = $directionParam === 'desc' ? 'DESC' : 'ASC';

$searchTerm = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
$perPage = 10;
$page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$page = ($page !== false && $page !== null && $page > 0) ? $page : 1;

$rows = [];
$totalRows = 0;
$totalPages = 1;
$dbError = null;
$conn = null;

try {
    $conn = open_database_connection();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
        handle_delete_user($conn);
    }

    if ($searchTerm !== '') {
        $like = '%' . $searchTerm . '%';
        $countStmt = $conn->prepare('SELECT COUNT(*) AS total FROM userdata WHERE username LIKE ? OR email LIKE ?');
        $countStmt->bind_param('ss', $like, $like);
    } else {
        $countStmt = $conn->prepare('SELECT COUNT(*) AS total FROM userdata');
    }

    $countStmt->execute();
    $countResult = $countStmt->get_result()->fetch_assoc();
    $countStmt->close();

    $totalRows = (int) ($countResult['total'] ?? 0);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $querySql = "SELECT id, username, email FROM userdata";
    if ($searchTerm !== '') {
        $querySql .= ' WHERE username LIKE ? OR email LIKE ?';
    }
    $querySql .= " ORDER BY {$sortColumn} {$sortDirection} LIMIT ? OFFSET ?";

    $stmt = $conn->prepare($querySql);
    if ($searchTerm !== '') {
        $like = '%' . $searchTerm . '%';
        $stmt->bind_param('ssii', $like, $like, $perPage, $offset);
    } else {
        $stmt->bind_param('ii', $perPage, $offset);
    }

    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    error_log('Admin panel database error: ' . $e->getMessage());
    $dbError = 'Could not load user records right now.';
} finally {
    if ($conn instanceof mysqli) {
        $conn->close();
    }
}

$flash = pop_flash();

function build_query_url(array $overrides): string
{
    $params = array_merge($_GET, $overrides);
    return '?' . http_build_query($params);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel - WeatherNow</title>
</head>
<body class="bg-light">
    <main class="container py-4">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h1 class="h3 mb-0">Registered Users (<?= $totalRows ?>)</h1>
            <a href="dashboard.php" class="btn btn-outline-success btn-sm">Back to Dashboard</a>
        </div>

        <?php if ($flash !== null): ?>
            <div class="alert alert-<?= escape_html($flash['type']) ?>" role="alert">
                <?= escape_html($flash['message']) ?>
            </div>
        <?php endif; ?>

        <?php if ($dbError !== null): ?>
            <div class="alert alert-danger" role="alert">
                <?= escape_html($dbError) ?>
            </div>
        <?php endif; ?>

        <form method="get" class="row g-2 mb-3">
            <div class="col-sm-8 col-md-6">
                <input
                    type="search"
                    name="q"
                    value="<?= escape_html($searchTerm) ?>"
                    class="form-control"
                    placeholder="Search by username or email"
                >
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-success">Search</button>
                <?php if ($searchTerm !== ''): ?>
                    <a href="?" class="btn btn-outline-secondary">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <div class="table-responsive bg-white border rounded">
            <table class="table table-striped table-hover mb-0">
                <thead>
                    <tr>
                        <?php foreach ($allowedSorts as $key => $label): ?>
                            <?php $nextDir = ($sortKey === $key && $sortDirection === 'ASC') ? 'desc' : 'asc'; ?>
                            <th>
                                <a href="<?= escape_html(build_query_url(['sort' => $key, 'dir' => $nextDir, 'page' => 1])) ?>">
                                    <?= escape_html(ucfirst($label)) ?>
                                </a>
                            </th>
                        <?php endforeach; ?>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr>
                            <td colspan="4" class="text-center text-muted py-4">0 results</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?= (int) $row['id'] ?></td>
                                <td><?= escape_html((string) $row['username']) ?></td>
                                <td><?= escape_html((string) $row['email']) ?></td>
                                <td class="text-end">
                                    <form method="post" class="d-inline" onsubmit="return confirm('Delete this user?');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="user_id" value="<?= (int) $row['id'] ?>">
                                        <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                                        <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <nav class="mt-3" aria-label="User pagination">
                <ul class="pagination pagination-sm">
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <li class="page-item <?= $i === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= escape_html(build_query_url(['page' => $i])) ?>">
                                <?= $i ?>
                            </a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        <?php endif; ?>
    </main>
</body>
</html>
