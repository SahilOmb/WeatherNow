<?php
declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

const SESSION_IDLE_LIMIT_SECONDS = 1800;
const SESSION_REGEN_INTERVAL_SECONDS = 600;
const MAX_SAVED_CITIES = 8;

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect_to(string $location): never
{
    header("Location: {$location}");
    exit();
}

function enforce_authenticated_session(): void
{
    if (empty($_SESSION['email']) || !is_string($_SESSION['email'])) {
        redirect_to('login.php');
    }

    $now = time();
    $lastActivity = $_SESSION['last_activity'] ?? $now;
    if (($now - (int) $lastActivity) > SESSION_IDLE_LIMIT_SECONDS) {
        $_SESSION = [];
        session_destroy();
        redirect_to('login.php?timeout=1');
    }
    $_SESSION['last_activity'] = $now;

    $lastRegen = $_SESSION['last_regeneration'] ?? 0;
    if (($now - (int) $lastRegen) > SESSION_REGEN_INTERVAL_SECONDS) {
        session_regenerate_id(true);
        $_SESSION['last_regeneration'] = $now;
    }
}

function build_greeting(string $email): string
{
    $hour = (int) date('G');
    $salutation = match (true) {
        $hour < 12 => 'Good morning',
        $hour < 17 => 'Good afternoon',
        default => 'Good evening',
    };

    $localPart = strstr($email, '@', true);
    $displayName = $localPart !== false && $localPart !== '' ? ucfirst($localPart) : $email;
    return "{$salutation}, {$displayName}";
}

function handle_city_update(): ?string
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        return 'Invalid form token. Please try again.';
    }

    if (!isset($_SESSION['saved_cities']) || !is_array($_SESSION['saved_cities'])) {
        $_SESSION['saved_cities'] = [];
    }

    $action = $_POST['city_action'] ?? '';
    $rawCity = isset($_POST['city']) && is_string($_POST['city']) ? trim($_POST['city']) : '';

    if ($action === 'add') {
        if ($rawCity === '' || strlen($rawCity) > 60 || !preg_match('/^[\p{L}\s\-\.,]+$/u', $rawCity)) {
            return 'Enter a valid city name (letters, spaces, hyphens, or commas only).';
        }
        if (count($_SESSION['saved_cities']) >= MAX_SAVED_CITIES) {
            return 'You can save up to ' . MAX_SAVED_CITIES . ' cities.';
        }
        foreach ($_SESSION['saved_cities'] as $existing) {
            if (strcasecmp($existing, $rawCity) === 0) {
                return "{$rawCity} is already in your saved list.";
            }
        }
        $_SESSION['saved_cities'][] = $rawCity;
        return null;
    }

    if ($action === 'remove') {
        $_SESSION['saved_cities'] = array_values(array_filter(
            $_SESSION['saved_cities'],
            static fn (string $city): bool => strcasecmp($city, $rawCity) !== 0
        ));
    }

    return null;
}

enforce_authenticated_session();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (!isset($_SESSION['saved_cities']) || !is_array($_SESSION['saved_cities'])) {
    $_SESSION['saved_cities'] = ['Pune', 'Mumbai'];
}

$formError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formError = handle_city_update();
    if ($formError === null) {
        redirect_to('dashboard.php');
    }
}

$userEmail = $_SESSION['email'];
$greeting = build_greeting($userEmail);
$savedCities = $_SESSION['saved_cities'];
$minutesUntilTimeout = (int) ceil(SESSION_IDLE_LIMIT_SECONDS / 60);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WeatherNow</title>
</head>

<body>
    <nav class="navbar navbar-expand-sm navbar-light bg-success">
        <div class="container">
            <a class="navbar-brand" href="dashboard.php" style="font-weight:bold; color:white;">Dashboard</a>
            <button class="navbar-toggler d-lg-none" type="button" data-bs-toggle="collapse"
                data-bs-target="#collapsibleNavId" aria-controls="collapsibleNavId" aria-expanded="false"
                aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="collapsibleNavId">
                <ul class="navbar-nav m-auto mt-2 mt-lg-0">
                    <li class="nav-item">
                        <span class="nav-link text-white-50">Signed in as <?= escape_html($userEmail) ?></span>
                    </li>
                </ul>
                <div class="d-flex my-2 my-lg-0">
                    <a href="./logout.php" class="btn btn-light my-2 my-sm-0"
                        style="font-weight:bolder;color:green;">
                        logout</a>
                </div>
            </div>
        </div>
    </nav>

    <main class="container p-4 mt-4">
        <h2>Welcome To Dashboard</h2>
        <p class="text-muted mb-4">
            <?= escape_html($greeting) ?> &middot; Session stays active for <?= $minutesUntilTimeout ?> minutes of inactivity.
        </p>

        <?php if ($formError !== null): ?>
            <div class="alert alert-warning" role="alert">
                <?= escape_html($formError) ?>
            </div>
        <?php endif; ?>

        <section class="mb-4">
            <h3 class="h5 mb-3">Saved Locations (<?= count($savedCities) ?>/<?= MAX_SAVED_CITIES ?>)</h3>
            <form method="post" class="row g-2 mb-3">
                <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="city_action" value="add">
                <div class="col-sm-6 col-md-4">
                    <input type="text" name="city" class="form-control" placeholder="Add a city (e.g. Bengaluru)" required>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-success">Save City</button>
                </div>
            </form>

            <ul class="list-group" style="max-width: 420px;">
                <?php foreach ($savedCities as $city): ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center">
                        <span><?= escape_html($city) ?></span>
                        <form method="post" class="m-0">
                            <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="city_action" value="remove">
                            <input type="hidden" name="city" value="<?= escape_html($city) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    </main>
</body>

</html>
