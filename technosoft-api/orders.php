<?php
// orders.php — GET  /api/orders.php                      → the logged-in customer's orders
//              GET  /api/orders.php?order_number=TS-..  → one order + its items
//              POST /api/orders.php                      → create an order (checkout)
//
// Security: the customer comes from the login session and every price comes
// from the products table. Any customer_id or price in the request is ignored.
// Staff (agent/admin) can see all orders, or filter with ?customer_id=1.
//
// Schema notes: orders.customer_id is NOT NULL (checkout requires a logged-in
// account — matches how support_tickets works). orders itself has no
// name/email/phone columns; contact info lives on the customer's account via
// customer_id, and delivery_address is the only per-order address field.
// payment_method is a strict ENUM('mobile_money','card','bank_transfer').

require "cors.php";
require "db.php";
require "auth.php";
require "pricing.php";
require "mailer.php";

$user = requireLogin($pdo);

// Frontend sends "Mobile Money" / "Card" / "Bank Transfer" — map to the DB's enum values.
function mapPaymentMethod($label) {
    $map = [
        'Mobile Money' => 'mobile_money',
        'Card' => 'card',
        'Bank Transfer' => 'bank_transfer',
    ];
    return $map[$label] ?? null;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (!empty($_GET['order_number'])) {
        $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_number = ?");
        $stmt->execute([$_GET['order_number']]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        // Same answer for "doesn't exist" and "not yours", so numbers can't be probed.
        if (!$order || (!isStaff($user) && (int) $order['customer_id'] !== $user['id'])) {
            sendError(404, "Order not found");
        }
        $items = $pdo->prepare("
            SELECT oi.*, p.name AS product_name
            FROM order_items oi
            JOIN products p ON p.id = oi.product_id
            WHERE oi.order_id = ?
        ");
        $items->execute([$order['id']]);
        $order['items'] = $items->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($order);
        exit();
    }

    $sql = "SELECT * FROM orders";
    $params = [];
    if (!isStaff($user)) {
        $sql .= " WHERE customer_id = ?";
        $params[] = $user['id'];
    } elseif (!empty($_GET['customer_id'])) {
        $sql .= " WHERE customer_id = ?";
        $params[] = $_GET['customer_id'];
    }
    $sql .= " ORDER BY created_at DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

if ($method === 'POST') {
    $data = readJsonBody();
    $address = textField($data, 'address');
    $items = $data['items'] ?? null;

    if ($address === '' || !is_array($items) || !$items) {
        sendError(400, "Missing required order fields");
    }

    $paymentMethod = mapPaymentMethod(textField($data, 'payment'));
    if (!$paymentMethod) {
        sendError(400, "Unrecognized payment method. Expected Mobile Money, Card, or Bank Transfer.");
    }

    // Only the product id and quantity are taken from the request.
    $quantities = [];
    foreach ($items as $item) {
        $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $qty = filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if (!$id || !$qty) sendError(400, "Your cart has an invalid product or quantity.");
        $quantities[$id] = ($quantities[$id] ?? 0) + $qty;
    }

    $placeholders = implode(',', array_fill(0, count($quantities), '?'));
    $onlyPublished = hasAdminColumns($pdo) ? "AND p.status = 'published'" : "";
    $stmt = $pdo->prepare("
        SELECT p.id, p.price, " . activeDiscountSql($pdo) . " AS discount
        FROM products p
        WHERE p.id IN ({$placeholders}) {$onlyPublished}
    ");
    $stmt->execute(array_keys($quantities));
    $prices = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $prices[(int) $p['id']] = finalPrice((float) $p['price'], (float) $p['discount']);
    }
    if (count($prices) !== count($quantities)) {
        sendError(400, "A product in your cart is no longer available. Please remove it and try again.");
    }

    $subtotal = 0;
    foreach ($quantities as $id => $qty) {
        $subtotal += $prices[$id] * $qty;
    }
    $deliveryFee = 100;
    $total = $subtotal + $deliveryFee;
    if ($total > 99999999) sendError(400, "This order is too large to place online. Please contact us.");

    // If prices changed while the customer was shopping, show them the new total
    // instead of silently charging a different amount.
    if (isset($data['expected_total']) && (float) $data['expected_total'] !== (float) $total) {
        sendError(409, "Some prices have changed. Your cart has been updated, so please check the new total before ordering.", ["prices" => $prices]);
    }

    $orderNumber = "TS-" . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5)) . "-" . substr((string) time(), -4);

    try {
        $pdo->beginTransaction();

        $insertOrder = $pdo->prepare("
            INSERT INTO orders (order_number, customer_id, order_status, subtotal, delivery_fee, total, payment_status, payment_method, delivery_address)
            VALUES (?, ?, 'pending', ?, ?, ?, 'unpaid', ?, ?)
        ");
        $insertOrder->execute([
            $orderNumber, $user['id'], $subtotal, $deliveryFee, $total, $paymentMethod, $address,
        ]);
        $orderId = $pdo->lastInsertId();

        $insertItem = $pdo->prepare("
            INSERT INTO order_items (order_id, product_id, quantity, unit_price, subtotal)
            VALUES (?, ?, ?, ?, ?)
        ");
        foreach ($quantities as $id => $qty) {
            $insertItem->execute([$orderId, $id, $qty, $prices[$id], $prices[$id] * $qty]);
        }

        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Order failed: " . $e->getMessage()); // details stay in the server log
        sendError(500, "Couldn't place your order. Please try again.");
    }

    // Email confirmation is best-effort — never blocks the order itself.
    // It only goes to the account's own address, so it can't be used to email strangers.
    $emailSent = sendOrderConfirmationEmail($user['email'], htmlspecialchars($user['name']), $orderNumber, $total);

    echo json_encode([
        "id" => $orderId,
        "order_number" => $orderNumber,
        "tracking_number" => $orderNumber,
        "total" => $total,
        "status" => "pending",
        "email_sent" => $emailSent,
    ]);
    exit();
}

http_response_code(405);
echo json_encode(["error" => "Method not allowed"]);
