<?php
// messages.php — GET  /api/messages.php?ticket_id=5 → the reply thread for a ticket
//                POST /api/messages.php             → add a reply to a ticket
//
// Customers can only use their own tickets. Staff (agent/admin) can use any.

require "cors.php";
require "db.php";
require "auth.php";

$user = requireLogin($pdo);
$method = $_SERVER['REQUEST_METHOD'];

// Stops with a 404 unless this user may see the ticket. Someone else's ticket
// and a ticket that doesn't exist look the same, so ids can't be probed.
function requireTicketAccess(PDO $pdo, array $user, $ticketId): int {
    $ticketId = filter_var($ticketId, FILTER_VALIDATE_INT);
    if (!$ticketId) sendError(400, "ticket_id is required");

    $stmt = $pdo->prepare("SELECT customer_id FROM support_tickets WHERE id = ?");
    $stmt->execute([$ticketId]);
    $ownerId = $stmt->fetchColumn();
    if ($ownerId === false || (!isStaff($user) && (int) $ownerId !== $user['id'])) {
        sendError(404, "Ticket not found");
    }
    return $ticketId;
}

if ($method === 'GET') {
    $ticketId = requireTicketAccess($pdo, $user, $_GET['ticket_id'] ?? null);
    // Internal notes are for staff only.
    $hideNotes = isStaff($user) ? "" : "AND m.is_internal_note = 0";
    $stmt = $pdo->prepare("
        SELECT m.id, m.message, m.created_at, u.name AS sender_name,
               CASE WHEN m.sender_type = 'agent' THEN 'staff' ELSE 'customer' END AS sender_type
        FROM support_ticket_messages m
        JOIN users u ON u.id = m.sender_id
        WHERE m.ticket_id = ? {$hideNotes}
        ORDER BY m.created_at ASC, m.id ASC
    ");
    $stmt->execute([$ticketId]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

if ($method === 'POST') {
    $data = readJsonBody();
    $ticketId = requireTicketAccess($pdo, $user, $data['ticket_id'] ?? null);
    $message = textField($data, 'message');
    if ($message === '') sendError(400, "message is required");

    // The sender is the logged-in user, whatever the request claims.
    $insert = $pdo->prepare("
        INSERT INTO support_ticket_messages (ticket_id, sender_id, sender_type, message)
        VALUES (?, ?, ?, ?)
    ");
    $insert->execute([$ticketId, $user['id'], isStaff($user) ? 'agent' : 'customer', $message]);

    echo json_encode(["id" => $pdo->lastInsertId(), "created_at" => date('c')]);
    exit();
}

sendError(405, "Method not allowed");
