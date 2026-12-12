<?php

/** Customer returns (after delivery) and refunds. Courier RTO is handled separately on the RTO page. */
class ReturnController
{
    public function index(): void
    {
        $db = getConnection();

        $returns = $db->query(
            "SELECT r.*, o.order_number, o.shipping_name, o.total FROM returns r JOIN orders o ON o.id = r.order_id ORDER BY r.id DESC LIMIT 100"
        )->fetchAll();

        $refunds = $db->query(
            "SELECT f.*, o.order_number FROM refunds f JOIN orders o ON o.id = f.order_id ORDER BY f.id DESC LIMIT 100"
        )->fetchAll();

        $refundsDue = PaymentController::refundsDue($db);

        view('returns', compact('returns', 'refunds', 'refundsDue'));
    }

    public function create(): void
    {
        checkCsrf();
        $db      = getConnection();
        $orderId = (int) ($_POST['order_id'] ?? 0);

        $order = $db->prepare('SELECT id, status FROM orders WHERE id = ?');
        $order->execute([$orderId]);
        $row = $order->fetch();

        $open = $db->prepare("SELECT COUNT(*) FROM returns WHERE order_id = ? AND status IN ('requested','approved')");
        $open->execute([$orderId]);

        if (!$row || $row['status'] !== 'delivered') {
            flash('danger', 'A return can only be started for a delivered order.');
        } elseif ((int) $open->fetchColumn() > 0) {
            flash('danger', 'This order already has an open return.');
        } else {
            $db->prepare('INSERT INTO returns (order_id, reason) VALUES (?, ?)')->execute([$orderId, mb_substr(trim($_POST['reason'] ?? ''), 0, 255) ?: null]);
            logActivity('return_created', 'order', $orderId);
            flash('success', 'Return started. Whole orders are returned; stock is added back when you mark it received.');
        }

        redirect(backTo('/returns'));
    }

    public function setStatus(): void
    {
        checkCsrf();
        $db     = getConnection();
        $id     = (int) ($_POST['id'] ?? 0);
        $status = $_POST['status'] ?? '';

        $statement = $db->prepare('SELECT * FROM returns WHERE id = ?');
        $statement->execute([$id]);
        $return = $statement->fetch();

        if (!$return || !in_array($status, ['approved', 'rejected', 'received'], true) || in_array($return['status'], ['received', 'rejected'], true)) {
            flash('danger', 'That change is not possible.');
            redirect('/returns');
        }

        try {
            $db->beginTransaction();

            if ($status === 'received') {
                // Marks the order returned and restocks it (it was delivered, so no courier RTO is involved)
                OrderService::changeStatus($db, (int) $return['order_id'], 'returned', ['note' => 'Customer return #' . $id . ' received']);
                $db->prepare('UPDATE returns SET restocked = 1 WHERE id = ?')->execute([$id]);
            }

            $db->prepare('UPDATE returns SET status = ? WHERE id = ?')->execute([$status, $id]);
            $db->commit();

            logActivity('return_' . $status, 'return', $id);
            flash('success', 'Return ' . $status . '.');
        } catch (InvalidArgumentException $exception) {
            $db->rollBack();
            flash('danger', $exception->getMessage());
        }

        redirect('/returns');
    }

    public function refund(): void
    {
        checkCsrf();
        $db      = getConnection();
        $orderId = (int) ($_POST['order_id'] ?? 0);
        $amount  = round((float) ($_POST['amount'] ?? 0), 2);

        $payment = $db->prepare("SELECT id, amount, status FROM payments WHERE order_id = ? AND status IN ('paid','refunded') ORDER BY id LIMIT 1");
        $payment->execute([$orderId]);
        $pay = $payment->fetch();

        $given = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE order_id = ?');
        $given->execute([$orderId]);
        $already = (float) $given->fetchColumn();

        if (!$pay) {
            flash('danger', 'This order has no paid payment to refund.');
        } elseif ($amount <= 0 || $amount > (float) $pay['amount'] - $already + 0.005) {
            flash('danger', 'Enter an amount up to ' . money((float) $pay['amount'] - $already) . '.');
        } else {
            $db->beginTransaction();
            $db->prepare('INSERT INTO refunds (order_id, return_id, amount, method, reference, reason, refunded_at, created_by) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)')
               ->execute([
                   $orderId, (int) ($_POST['return_id'] ?? 0) ?: null, $amount,
                   mb_substr(trim($_POST['method'] ?? ''), 0, 50) ?: null,
                   mb_substr(trim($_POST['reference'] ?? ''), 0, 100) ?: null,
                   mb_substr(trim($_POST['reason'] ?? ''), 0, 255) ?: null,
                   $_SESSION['admin_id'] ?? null,
               ]);

            if ($already + $amount >= (float) $pay['amount'] - 0.005) {
                $db->prepare("UPDATE payments SET status = 'refunded' WHERE id = ?")->execute([$pay['id']]);
            }

            $db->commit();
            logActivity('refund', 'order', $orderId, money($amount));
            flash('success', 'Refund of ' . money($amount) . ' recorded. (Send the money to the customer yourself; this only records it.)');
        }

        redirect(backTo('/returns'));
    }
}
