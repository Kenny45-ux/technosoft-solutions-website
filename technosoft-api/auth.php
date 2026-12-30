<?php
// auth.php — who is making this request?
//
// The answer always comes from the PHP session created by login.php or
// register.php. Never trust a customer_id, name or role sent by the browser:
// anyone can edit those.

function startSession(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'path' => '/',
        'secure' => $https,     // HTTPS-only on the live site, still works on local HTTP
        'httponly' => true,     // JavaScript can't read the session cookie
        'samesite' => 'Lax',    // other websites can't send requests as the customer
    ]);
    session_start();
}

function sendError(int $status, string $message, array $extra = []): never {
    http_response_code($status);
    echo json_encode(["error" => $message] + $extra);
    exit();
}

/** Returns the logged-in user from the database, or stops with a 401. */
function requireLogin(PDO $pdo): array {
    startSession();
    if (empty($_SESSION['user_id'])) {
        sendError(401, "Please log in to continue.");
    }
    $userId = (int) $_SESSION['user_id'];
    session_write_close(); // don't hold the session lock during the request

    $stmt = $pdo->prepare("SELECT id, name, email, role FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        sendError(401, "Please log in to continue.");
    }
    $user['id'] = (int) $user['id'];
    return $user;
}

function isStaff(array $user): bool {
    return in_array($user['role'], ['agent', 'admin'], true);
}

/** Reads the JSON request body. Always returns an array. */
function readJsonBody(): array {
    $data = json_decode(file_get_contents("php://input"), true);
    return is_array($data) ? $data : [];
}

/** A trimmed text field from the request, or '' if missing or not text. */
function textField(array $data, string $key): string {
    return is_string($data[$key] ?? null) ? trim($data[$key]) : '';
}
