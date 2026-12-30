<?php
// pricing.php — the one place that decides what a product costs.
// products.php (what the customer sees) and orders.php (what they are charged)
// both use it, so the two can't drift apart.

/** True once admin_schema.sql has added the status/promo columns. */
function hasAdminColumns(PDO $pdo): bool {
    static $result = null;
    if ($result !== null) return $result;
    try {
        $pdo->query("SELECT status, promo_start, promo_end FROM products LIMIT 1");
        $result = true;
    } catch (PDOException $e) {
        $result = false;
    }
    return $result;
}

/** SQL for the discount that applies today (0 once a promotion has ended).
 *  Blank dates saved by older versions are stored as 0000-00-00: no end date. */
function activeDiscountSql(PDO $pdo): string {
    return hasAdminColumns($pdo)
        ? "CASE WHEN p.promo_end > '0000-00-00' AND p.promo_end < CURDATE() THEN 0 ELSE p.discount_percent END"
        : "p.discount_percent";
}

/** Same rounding as finalPrice() in TechnosoftStoreV2.jsx (Math.round). */
function finalPrice(float $listPrice, float $discountPercent): int {
    return (int) floor($listPrice * (1 - $discountPercent / 100) + 0.5);
}
