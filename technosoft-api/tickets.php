<?php
// tickets.php — GET /api/tickets.php  → the logged-in customer's tickets
//              POST /api/tickets.php → create a ticket
//
// The customer comes from the login session; any customer_id in the request is
// ignored. Staff (agent/admin) see all tickets, or filter with ?customer_id=1.
//
// Uses prepared statements throughout — never concatenate user input into SQL.

require "cors.php";
require "db.php";
require "auth.php";

$user = requireLogin($pdo);

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $sql = "
        SELECT t.id, t.ticket_number, t.subject, t.description, t.created_at, t.updated_at,
               c.name AS category, p.name AS priority, s.name AS status
        FROM support_tickets t
        JOIN support_ticket_categories c ON c.id = t.category_id
        JOIN support_ticket_priorities p ON p.id = t.priority_id
        JOIN support_ticket_statuses s ON s.id = t.status_id
    ";
    $params = [];
    if (!isStaff($user)) {
        $sql .= " WHERE t.customer_id = ?";
        $params[] = $user['id'];
    } elseif (!empty($_GET['customer_id'])) {
        $sql .= " WHERE t.customer_id = ?";
        $params[] = $_GET['customer_id'];
    }
    $sql .= " ORDER BY t.created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

if ($method === 'POST') {
    $data = readJsonBody();
    $subject = textField($data, 'subject');
    $description = textField($data, 'description');
    $category = textField($data, 'category');
    $priority = textField($data, 'priority');

    // Basic validation — expand this with real checks before going live.
    if ($subject === '' || $description === '') {
        http_response_code(400);
        echo json_encode(["error" => "Missing required fields"]);
        exit();
    }

    try {
        // Case-insensitive lookups so "IT Support" / "it support" / "It Support" all match.
        $catStmt = $pdo->prepare("SELECT id FROM support_ticket_categories WHERE LOWER(name) = LOWER(?)");
        $catStmt->execute([$category]);
        $categoryId = $catStmt->fetchColumn();

        $prioStmt = $pdo->prepare("SELECT id FROM support_ticket_priorities WHERE LOWER(name) = LOWER(?)");
        $prioStmt->execute([$priority]);
        $priorityId = $prioStmt->fetchColumn();

        $statusStmt = $pdo->query("SELECT id, name FROM support_ticket_statuses WHERE LOWER(name) = 'open' LIMIT 1");
        $openStatus = $statusStmt->fetch(PDO::FETCH_ASSOC);

        // Fail with a clear, specific JSON error instead of letting a bad foreign key
        // throw an uncaught PDOException (which prints raw HTML, not JSON).
        if ($categoryId === false) {
            http_response_code(400);
            echo json_encode(["error" => "Unknown ticket category: \"{$category}\". Check it matches a row in support_ticket_categories."]);
            exit();
        }
        if ($priorityId === false) {
            http_response_code(400);
            echo json_encode(["error" => "Unknown ticket priority: \"{$priority}\". Check it matches a row in support_ticket_priorities."]);
            exit();
        }
        if (!$openStatus) {
            http_response_code(500);
            echo json_encode(["error" => "No status named 'Open' (case-insensitive) found in support_ticket_statuses."]);
            exit();
        }

        $ticketNumber = "TS-" . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)) . "-" . substr((string) time(), -3);

        $insert = $pdo->prepare("
            INSERT INTO support_tickets (ticket_number, customer_id, category_id, priority_id, status_id, subject, description)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $insert->execute([
            $ticketNumber, $user['id'], $categoryId, $priorityId, $openStatus['id'],
            $subject, $description,
        ]);

        echo json_encode([
            "id" => $pdo->lastInsertId(),
            "ticket_number" => $ticketNumber,
            "status" => $openStatus['name'],
        ]);
        exit();
    } catch (PDOException $e) {
        error_log("Ticket failed: " . $e->getMessage()); // details stay in the server log
        sendError(500, "Couldn't submit your ticket. Please try again.");
    }
}

http_response_code(405);
echo json_encode(["error" => "Method not allowed"]);
