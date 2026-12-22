<?php
declare(strict_types=1);

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

const MAX_SAVED_LAPS = 50;
const MAX_ELAPSED_CENTISECONDS = 35999999; // 99:59:59.99

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect_self(): never
{
    $path = strtok($_SERVER['REQUEST_URI'] ?? 'stopwatch.php', '?') ?: 'stopwatch.php';
    header("Location: {$path}");
    exit();
}

function set_stopwatch_flash(string $type, string $message): void
{
    $_SESSION['stopwatch_flash'] = [
        'type' => $type,
        'message' => $message,
    ];
}

function pop_stopwatch_flash(): ?array
{
    if (!isset($_SESSION['stopwatch_flash']) || !is_array($_SESSION['stopwatch_flash'])) {
        return null;
    }

    $flash = $_SESSION['stopwatch_flash'];
    unset($_SESSION['stopwatch_flash']);
    return $flash;
}

function initialize_stopwatch_state(): void
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    if (!isset($_SESSION['stopwatch_laps']) || !is_array($_SESSION['stopwatch_laps'])) {
        $_SESSION['stopwatch_laps'] = [];
    }

    if (!isset($_SESSION['server_timer']) || !is_array($_SESSION['server_timer'])) {
        $_SESSION['server_timer'] = [
            'running' => false,
            'started_at' => null,
            'accumulated_cs' => 0,
        ];
    }
}

function current_server_centiseconds(array $timer): int
{
    $accumulated = max(0, (int) ($timer['accumulated_cs'] ?? 0));
    if (!empty($timer['running']) && isset($timer['started_at'])) {
        $elapsed = (int) round((microtime(true) - (float) $timer['started_at']) * 100);
        return min(MAX_ELAPSED_CENTISECONDS, $accumulated + max(0, $elapsed));
    }

    return min(MAX_ELAPSED_CENTISECONDS, $accumulated);
}

function split_centiseconds(int $totalCentiseconds): array
{
    $clamped = max(0, min(MAX_ELAPSED_CENTISECONDS, $totalCentiseconds));
    $count = $clamped % 100;
    $totalSeconds = intdiv($clamped, 100);
    $sec = $totalSeconds % 60;
    $totalMinutes = intdiv($totalSeconds, 60);
    $min = $totalMinutes % 60;
    $hr = intdiv($totalMinutes, 60);

    return [
        'hr' => str_pad((string) $hr, 2, '0', STR_PAD_LEFT),
        'min' => str_pad((string) $min, 2, '0', STR_PAD_LEFT),
        'sec' => str_pad((string) $sec, 2, '0', STR_PAD_LEFT),
        'count' => str_pad((string) $count, 2, '0', STR_PAD_LEFT),
    ];
}

function format_centiseconds(int $totalCentiseconds): string
{
    $parts = split_centiseconds($totalCentiseconds);
    return "{$parts['hr']}:{$parts['min']}:{$parts['sec']}.{$parts['count']}";
}

function parse_duration_input(string $raw): ?int
{
    $trimmed = trim($raw);
    if (!preg_match('/^(\d{1,2}):([0-5]\d):([0-5]\d)\.(\d{2})$/', $trimmed, $matches)) {
        return null;
    }

    $hours = (int) $matches[1];
    $minutes = (int) $matches[2];
    $seconds = (int) $matches[3];
    $centiseconds = (int) $matches[4];

    return (((($hours * 60) + $minutes) * 60) + $seconds) * 100 + $centiseconds;
}

function compute_lap_summary(array $laps): array
{
    if (empty($laps)) {
        return [
            'count' => 0,
            'fastest' => null,
            'slowest' => null,
            'average' => null,
            'total' => 0,
        ];
    }

    $durations = array_map(
        static fn (array $lap): int => max(0, (int) ($lap['centiseconds'] ?? 0)),
        $laps
    );
    $total = array_sum($durations);
    $count = count($durations);

    return [
        'count' => $count,
        'fastest' => min($durations),
        'slowest' => max($durations),
        'average' => intdiv($total, $count),
        'total' => $total,
    ];
}

function handle_stopwatch_post(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        set_stopwatch_flash('error', 'Security token expired. Reload the page and try again.');
        redirect_self();
    }

    $action = isset($_POST['timer_action']) && is_string($_POST['timer_action'])
        ? $_POST['timer_action']
        : '';

    $timer = &$_SESSION['server_timer'];

    if ($action === 'server_start') {
        if (empty($timer['running'])) {
            $timer['running'] = true;
            $timer['started_at'] = microtime(true);
            set_stopwatch_flash('ok', 'Server backup timer started.');
        }
        redirect_self();
    }

    if ($action === 'server_stop') {
        if (!empty($timer['running'])) {
            $timer['accumulated_cs'] = current_server_centiseconds($timer);
            $timer['running'] = false;
            $timer['started_at'] = null;
            set_stopwatch_flash('ok', 'Server backup timer paused at ' . format_centiseconds($timer['accumulated_cs']) . '.');
        }
        redirect_self();
    }

    if ($action === 'server_reset') {
        $timer = [
            'running' => false,
            'started_at' => null,
            'accumulated_cs' => 0,
        ];
        set_stopwatch_flash('ok', 'Server backup timer reset to 00:00:00.00.');
        redirect_self();
    }

    if ($action === 'save_lap') {
        if (count($_SESSION['stopwatch_laps']) >= MAX_SAVED_LAPS) {
            set_stopwatch_flash('error', 'Lap limit reached (' . MAX_SAVED_LAPS . ' laps). Clear laps to add more.');
            redirect_self();
        }

        $label = isset($_POST['lap_label']) && is_string($_POST['lap_label'])
            ? trim($_POST['lap_label'])
            : '';
        if ($label === '') {
            $label = 'Lap #' . (count($_SESSION['stopwatch_laps']) + 1);
        } elseif (strlen($label) > 40) {
            set_stopwatch_flash('error', 'Lap label must be 40 characters or fewer.');
            redirect_self();
        }

        $manualTime = isset($_POST['lap_time']) && is_string($_POST['lap_time'])
            ? trim($_POST['lap_time'])
            : '';
        $centiseconds = $manualTime !== ''
            ? parse_duration_input($manualTime)
            : current_server_centiseconds($timer);

        if ($centiseconds === null || $centiseconds <= 0) {
            set_stopwatch_flash('error', 'Use HH:MM:SS.CC format (for example 00:01:24.50) or start the server timer first.');
            redirect_self();
        }

        $_SESSION['stopwatch_laps'][] = [
            'id' => bin2hex(random_bytes(6)),
            'label' => $label,
            'centiseconds' => $centiseconds,
            'recorded_at' => date('H:i:s'),
        ];

        set_stopwatch_flash('ok', 'Saved "' . $label . '" (' . format_centiseconds($centiseconds) . ').');
        redirect_self();
    }

    if ($action === 'delete_lap') {
        $lapId = isset($_POST['lap_id']) && is_string($_POST['lap_id']) ? $_POST['lap_id'] : '';
        $_SESSION['stopwatch_laps'] = array_values(array_filter(
            $_SESSION['stopwatch_laps'],
            static fn (array $lap): bool => ($lap['id'] ?? '') !== $lapId
        ));
        set_stopwatch_flash('ok', 'Removed lap entry.');
        redirect_self();
    }

    if ($action === 'clear_laps') {
        $_SESSION['stopwatch_laps'] = [];
        set_stopwatch_flash('ok', 'Cleared all saved laps.');
        redirect_self();
    }
}

initialize_stopwatch_state();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    handle_stopwatch_post();
}

$displayParts = split_centiseconds(current_server_centiseconds($_SESSION['server_timer']));
$savedLaps = $_SESSION['stopwatch_laps'];
$summary = compute_lap_summary($savedLaps);
$flash = pop_stopwatch_flash();
$serverRunning = !empty($_SESSION['server_timer']['running']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Design Stopwatch using HTML CSS and JavaScript</title>
    <link rel="stylesheet" href="stopwatch.css">
</head>

<body>
    <div class="container">
        <h1>Stop Watch</h1>
        <div id="time">
            <span class="digit" id="hr"><?= escape_html($displayParts['hr']) ?></span>
            <span class="txt">Hr</span>
            <span class="digit" id="min"><?= escape_html($displayParts['min']) ?></span>
            <span class="txt">Min</span>
            <span class="digit" id="sec"><?= escape_html($displayParts['sec']) ?></span>
            <span class="txt">Sec</span>
            <span class="digit" id="count"><?= escape_html($displayParts['count']) ?></span>
        </div>
        <div id="buttons">
            <button class="btn" id="start">Start</button>
            <button class="btn" id="stop">Stop</button>
            <button class="btn" id="reset">Reset</button>
        </div>

        <?php if ($flash !== null): ?>
            <p role="status" data-flash-type="<?= escape_html($flash['type']) ?>">
                <?= escape_html($flash['message']) ?>
            </p>
        <?php endif; ?>

        <section aria-label="Server lap tracker">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                <button type="submit" name="timer_action" value="server_start" <?= $serverRunning ? 'disabled' : '' ?>>
                    Server Start
                </button>
                <button type="submit" name="timer_action" value="server_stop" <?= !$serverRunning ? 'disabled' : '' ?>>
                    Server Stop
                </button>
                <button type="submit" name="timer_action" value="server_reset">
                    Server Reset
                </button>
            </form>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="timer_action" value="save_lap">
                <input type="text" name="lap_label" maxlength="40" placeholder="Lap label (optional)">
                <input type="text" name="lap_time" placeholder="HH:MM:SS.CC (blank = server timer)">
                <button type="submit">Save Lap</button>
            </form>

            <?php if ($summary['count'] > 0): ?>
                <p>
                    Laps: <?= $summary['count'] ?> |
                    Fastest: <?= escape_html(format_centiseconds((int) $summary['fastest'])) ?> |
                    Slowest: <?= escape_html(format_centiseconds((int) $summary['slowest'])) ?> |
                    Average: <?= escape_html(format_centiseconds((int) $summary['average'])) ?> |
                    Total: <?= escape_html(format_centiseconds((int) $summary['total'])) ?>
                </p>

                <ol>
                    <?php foreach ($savedLaps as $lap): ?>
                        <li>
                            <strong><?= escape_html((string) $lap['label']) ?></strong>
                            &mdash; <?= escape_html(format_centiseconds((int) $lap['centiseconds'])) ?>
                            (logged <?= escape_html((string) $lap['recorded_at']) ?>)
                            <form method="post" style="display:inline;">
                                <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="timer_action" value="delete_lap">
                                <input type="hidden" name="lap_id" value="<?= escape_html((string) $lap['id']) ?>">
                                <button type="submit">Remove</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ol>

                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= escape_html($_SESSION['csrf_token']) ?>">
                    <button type="submit" name="timer_action" value="clear_laps">Clear All Laps</button>
                </form>
            <?php endif; ?>
        </section>
    </div>

    <script src="Stopwatch.js"></script>
</body>

</html>
