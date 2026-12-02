<?php
/** Sakura Beaded Bags payments ledger: MySQL is the only source of truth. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/db.php';

function pay_out(array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function pay_fail(string $message, int $status = 422): void {
    pay_out(['ok' => false, 'error' => $message], $status);
}
function pay_csrf(): string {
    if (empty($_SESSION['sbb_payment_csrf'])) $_SESSION['sbb_payment_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['sbb_payment_csrf'];
}
function pay_id(mixed $v, string $name): int {
    if (!is_int($v) && !is_string($v)) throw new InvalidArgumentException("Invalid $name.");
    if (!preg_match('/^[1-9][0-9]*$/D', (string)$v)) throw new InvalidArgumentException("Invalid $name.");
    $id = filter_var((string)$v, FILTER_VALIDATE_INT);
    if ($id === false || $id > 2147483647) throw new InvalidArgumentException("Invalid $name.");
    return (int)$id;
}
function pay_amount(mixed $v): string {
    if (!is_string($v) && !is_int($v) && !is_float($v)) throw new InvalidArgumentException('Enter a valid payment amount.');
    $s = (string)$v;
    if (!preg_match('/^[0-9]{1,9}(\.[0-9]{1,2})?$/D', $s) || (float)$s <= 0) {
        throw new InvalidArgumentException('Amount must be positive with up to 2 decimal places.');
    }
    return number_format((float)$s, 2, '.', '');
}
function pay_percent(mixed $v): int {
    if (!is_string($v) && !is_int($v) && !is_float($v)) {
        throw new InvalidArgumentException('Enter a valid refund percentage.');
    }
    $s = (string)$v;
    if (!preg_match('/^[0-9]{1,3}(\.[0-9]{1,2})?$/D', $s)) {
        throw new InvalidArgumentException('Refund percentage must be from 0.01 to 100.00.');
    }
    $basisPoints = (int) round((float)$s * 100);
    if ($basisPoints < 1 || $basisPoints > 10000) {
        throw new InvalidArgumentException('Refund percentage must be from 0.01 to 100.00.');
    }
    return $basisPoints;
}
function pay_date(mixed $v): string {
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v)) throw new InvalidArgumentException('Invalid payment date.');
    $tz = new DateTimeZone('Asia/Manila');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, $tz);
    if (!$d || $d->format('Y-m-d') !== $v || $d > new DateTimeImmutable('today', $tz)) {
        throw new InvalidArgumentException('Payment date cannot be in the future.');
    }
    return $v;
}
function pay_order_status(string $status): string {
    if ($status === 'Paid') return 'Fully Paid';
    if ($status === 'Partial') return 'Partially Paid';
    return $status;
}
function pay_key(mixed $v): string {
    if (!is_string($v) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $v)) {
        throw new InvalidArgumentException('Invalid payment request. Reload this page and try again.');
    }
    return strtolower($v);
}
function pay_cents(string|float|int $v): int { return (int)round((float)$v * 100); }
function pay_code(int $id, string $prefix): string { return $prefix . '-' . str_pad((string)$id, 3, '0', STR_PAD_LEFT); }

$sessionId = $_SESSION['user_id'] ?? null;
$host = strtolower(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
$isLocal = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true) && in_array($host, ['127.0.0.1','localhost'], true);
$demo = $sessionId === 'demo' && DEMO_MODE && $isLocal;
$email = strtolower((string)($_SESSION['user_email'] ?? ''));
$allowed = array_map('strtolower', ALLOWED_ADMIN_EMAILS);
$real = $sessionId !== 'demo' && !empty($sessionId) && $email !== '' && in_array($email, $allowed, true);
if (!$demo && !$real) pay_fail('Sign in as an authorized administrator.', 403);
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST'); pay_fail('Method not allowed.', 405);
}

function pay_read(PDO $pdo): void {
    $rows = $pdo->query("SELECT o.order_id, o.order_date, o.due_date, o.production_status, o.archived_at,
        c.full_name, b.order_total, b.amount_paid, b.balance_due, b.payment_status
        FROM customer_orders o JOIN customers c ON c.customer_id = o.customer_id
        JOIN v_order_balances b ON b.order_id = o.order_id
        ORDER BY o.order_id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $orders = []; $byOrder = [];
    $sales = 0; $received = 0; $orderValue = 0;
    foreach ($rows as $r) {
        $id = (int)$r['order_id'];
        $orderDate = new DateTimeImmutable((string)$r['order_date'], new DateTimeZone('UTC'));
        $item = [
            'id' => pay_code($id, 'ORD'), 'rawId' => $id, 'customer' => (string)$r['full_name'],
            'date' => $orderDate->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d'),
            'dueDate' => (string)($r['due_date'] ?? ''),
            'total' => (float)$r['order_total'], 'paid' => (float)$r['amount_paid'],
            'balance' => (float)$r['balance_due'], 'status' => (string)$r['production_status'],
            'paymentStatus' => pay_order_status((string)$r['payment_status']),
            'archived' => $r['archived_at'] !== null,
        ];
        $orders[] = $item; $byOrder[$id] = $item;
        if ($item['status'] !== 'Cancelled') {
            $orderValue += pay_cents($r['order_total']);
            $sales += pay_cents($r['amount_paid']);
            $received += pay_cents($r['amount_paid']);
        }
    }
    $outstanding = max(0, $orderValue - $received);
    $payments = []; $running = [];
    $stmt = $pdo->query('SELECT p.payment_id, p.order_id, p.payment_date, p.amount, p.payment_status,
            p.payment_method, p.reference_number, COALESCE(refunds.refunded_amount, 0) AS refunded_amount
        FROM payments AS p
        LEFT JOIN (
            SELECT payment_id, SUM(amount) AS refunded_amount
            FROM payment_refunds GROUP BY payment_id
        ) AS refunds ON refunds.payment_id = p.payment_id
        ORDER BY p.payment_date ASC, p.payment_id ASC');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $oid = (int)$r['order_id'];
        if (!isset($byOrder[$oid])) continue;
        $paymentDate = new DateTimeImmutable((string)$r['payment_date'], new DateTimeZone('UTC'));
        $order = $byOrder[$oid];
        $paymentStatus = (string)$r['payment_status'];
        $grossCents = pay_cents($r['amount']);
        $refundedCents = $paymentStatus === 'Refunded'
            ? $grossCents
            : min($grossCents, pay_cents($r['refunded_amount']));
        $netCents = max(0, $grossCents - $refundedCents);
        $paidBefore = $running[$oid] ?? 0;
        if ($paymentStatus === 'Successful' && $order['status'] !== 'Cancelled') {
            $running[$oid] = $paidBefore + $netCents;
        }
        $paidToDate = $running[$oid] ?? $paidBefore;
        $dueBeforePayment = $order['status'] === 'Cancelled'
            ? 0
            : max(0, pay_cents($order['total']) - $paidBefore);
        $balanceAfter = $order['status'] === 'Cancelled'
            ? 0
            : max(0, pay_cents($order['total']) - $paidToDate);
        $payments[] = [
            'id' => pay_code((int)$r['payment_id'],'SLP'), 'rawId' => (int)$r['payment_id'],
            'orderId' => $order['id'], 'customer' => $order['customer'],
            'total' => $order['total'], 'orderPaid' => $order['paid'],
            'dueBeforePayment' => $dueBeforePayment / 100,
            'amount' => $netCents / 100, 'originalAmount' => $grossCents / 100,
            'previouslyPaid' => $paidBefore / 100, 'paidToDate' => $paidToDate / 100,
            'refundedAmount' => $refundedCents / 100,
            'refundableAmount' => max(0, $grossCents - $refundedCents) / 100,
            'balanceAfter' => $balanceAfter / 100, 'nextAmountToPay' => $balanceAfter / 100,
            'method' => (string)$r['payment_method'],
            'reference' => (string)($r['reference_number'] ?? ''),
            'date' => $paymentDate->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d'),
            'timestamp' => $paymentDate->format(DateTimeInterface::ATOM),
            'paymentStatus' => $paymentStatus,
            'status' => $balanceAfter === 0 ? 'Fully Paid' : 'Partially Paid',
        ];
    }
    usort($payments, static fn($a,$b) => $b['rawId'] <=> $a['rawId']);
    pay_out([
        'ok' => true, 'csrf' => pay_csrf(), 'orders' => $orders, 'payments' => $payments,
        'summary' => [
            'totalSales' => $sales / 100, 'received' => $received / 100,
            'orderValue' => $orderValue / 100,
            'outstanding' => $outstanding / 100,
            'collectionRate' => $orderValue > 0 ? round($received / $orderValue * 100, 1) : 0,
            'orderCount' => count(array_filter($orders, static fn($r) => $r['status'] !== 'Cancelled')),
        ],
        'note' => 'Total sales include successful payments only; cancelled and refunded payments are excluded.',
    ]);
}

function pay_create(PDO $pdo, array $data): array {
    $orderId = pay_id($data['orderId'] ?? null, 'order');
    $amount = pay_amount($data['amount'] ?? null);
    $method = $data['method'] ?? null;
    if (!is_string($method) || !in_array($method, ['GCash','Bank Transfer'], true)) {
        throw new InvalidArgumentException('Select a valid payment method.');
    }
    $reference = $data['reference'] ?? '';
    if (!is_string($reference) || strlen(trim($reference)) > 80) throw new InvalidArgumentException('Reference is limited to 80 characters.');
    $reference = trim($reference);
    if ($reference === '') throw new InvalidArgumentException('GCash and bank transfers require a reference.');
    $key = pay_key($data['requestKey'] ?? null);

    $pdo->beginTransaction();
    $claim = $pdo->prepare('INSERT IGNORE INTO payment_submission_keys (request_key) VALUES (?)');
    $claim->execute([$key]);
    if ($claim->rowCount() === 0) {
        $lookup = $pdo->prepare('SELECT payment_id FROM payment_submission_keys WHERE request_key = ? FOR UPDATE');
        $lookup->execute([$key]);
        $existing = $lookup->fetchColumn();
        if (!$existing) throw new RuntimeException('Payment request still processing. Refresh the page.');
        $pdo->commit();
        return ['ok' => true, 'paymentId' => pay_code((int)$existing, 'SLP'),
            'message' => 'Payment was already saved. No second payment recorded.', 'duplicate' => true];
    }
    // Lock the order BEFORE calculating balance; serializes concurrent payments for the same order.
    $lock = $pdo->prepare('SELECT production_status FROM customer_orders WHERE order_id = ? FOR UPDATE');
    $lock->execute([$orderId]);
    $order = $lock->fetch(PDO::FETCH_ASSOC);
    if (!$order) throw new InvalidArgumentException('Order does not exist.');
    if ($order['production_status'] === 'Cancelled') throw new InvalidArgumentException('Cannot accept payment for a cancelled order.');
    $balanceStmt = $pdo->prepare('SELECT order_total, amount_paid
        FROM v_order_balances WHERE order_id = ?');
    $balanceStmt->execute([$orderId]);
    $balance = $balanceStmt->fetch(PDO::FETCH_ASSOC);
    if (!$balance) throw new InvalidArgumentException('Order does not have a billable balance.');
    $total = pay_cents((string)$balance['order_total']);
    if ($total <= 0) throw new InvalidArgumentException('The order has no billable items.');
    $paid = pay_cents((string)$balance['amount_paid']);
    $remaining = max(0, $total - $paid);
    $cents = pay_cents($amount);
    if ($cents > $remaining) {
        throw new InvalidArgumentException('Payment exceeds remaining balance of ₱' . number_format($remaining / 100, 2));
    }
    if ($reference !== '') {
        $dup = $pdo->prepare('SELECT payment_id FROM payments WHERE payment_method = ? AND reference_number = ? LIMIT 1');
        $dup->execute([$method, $reference]);
        if ($dup->fetchColumn()) throw new InvalidArgumentException('That reference is already used with this payment method.');
    }
    $insert = $pdo->prepare('INSERT INTO payments (order_id, amount, payment_method, reference_number)
        VALUES (?, ?, ?, ?)');
    $insert->execute([$orderId, $amount, $method, $reference ?: null]);
    $paymentId = (int)$pdo->lastInsertId();
    $mark = $pdo->prepare('UPDATE payment_submission_keys SET payment_id = ? WHERE request_key = ?');
    $mark->execute([$paymentId, $key]);
    $pdo->commit();
    return ['ok' => true, 'paymentId' => pay_code($paymentId,'SLP'), 'duplicate' => false,
        'balance' => ($remaining - $cents) / 100, 'message' => 'Payment saved successfully.'];
}

function pay_create_refund(PDO $pdo, array $data): array {
    $paymentId = pay_id($data['paymentId'] ?? null, 'payment');
    $percent = pay_percent($data['refundPercent'] ?? null);
    $requestKey = pay_key($data['requestKey'] ?? null);

    $pdo->beginTransaction();
    $existing = $pdo->prepare('SELECT payment_id, refund_percent, amount
        FROM payment_refunds WHERE request_key = ? FOR UPDATE');
    $existing->execute([$requestKey]);
    $priorRequest = $existing->fetch(PDO::FETCH_ASSOC);
    if ($priorRequest) {
        if ((int)$priorRequest['payment_id'] !== $paymentId ||
            (int)round((float)$priorRequest['refund_percent'] * 100) !== $percent) {
            throw new InvalidArgumentException('This refund request key was already used. Refresh the page and retry.');
        }
        $pdo->commit();
        return [
            'ok' => true, 'paymentId' => pay_code($paymentId, 'SLP'),
            'refundPercent' => (float)$priorRequest['refund_percent'],
            'refundAmount' => (float)$priorRequest['amount'], 'duplicate' => true,
            'message' => 'This refund was already recorded. No duplicate refund was added.',
        ];
    }

    $findOrder = $pdo->prepare('SELECT order_id FROM payments WHERE payment_id = ?');
    $findOrder->execute([$paymentId]);
    $orderId = $findOrder->fetchColumn();
    if ($orderId === false) throw new InvalidArgumentException('Payment was not found.');
    $lockOrder = $pdo->prepare('SELECT order_id FROM customer_orders WHERE order_id = ? FOR UPDATE');
    $lockOrder->execute([(int)$orderId]);
    if (!$lockOrder->fetchColumn()) throw new InvalidArgumentException('The payment order was not found.');

    $lockPayment = $pdo->prepare('SELECT payment_status, amount FROM payments WHERE payment_id = ? FOR UPDATE');
    $lockPayment->execute([$paymentId]);
    $payment = $lockPayment->fetch(PDO::FETCH_ASSOC);
    if (!$payment || $payment['payment_status'] !== 'Successful') {
        throw new InvalidArgumentException('Only successful payments can be refunded.');
    }
    $originalCents = pay_cents($payment['amount']);
    $sumRefunds = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payment_refunds WHERE payment_id = ?');
    $sumRefunds->execute([$paymentId]);
    $alreadyRefunded = min($originalCents, pay_cents((string)$sumRefunds->fetchColumn()));
    $refundCents = (int) round($originalCents * $percent / 10000);
    $remainingCents = $originalCents - $alreadyRefunded;
    if ($refundCents < 1) throw new InvalidArgumentException('The selected percentage is less than the minimum refund of ₱0.01.');
    if ($refundCents > $remainingCents) {
        throw new InvalidArgumentException('Refund exceeds the remaining refundable balance of ₱' .
            number_format($remainingCents / 100, 2) . '.');
    }

    $insert = $pdo->prepare('INSERT INTO payment_refunds
        (payment_id, request_key, refund_percent, amount) VALUES (?, ?, ?, ?)');
    $insert->execute([
        $paymentId, $requestKey, number_format($percent / 100, 2, '.', ''),
        number_format($refundCents / 100, 2, '.', ''),
    ]);
    $fullyRefunded = $refundCents === $remainingCents;
    if ($fullyRefunded) {
        $update = $pdo->prepare("UPDATE payments SET payment_status = 'Refunded',
            remarks = CONCAT_WS(CHAR(10), NULLIF(remarks, ''), 'Fully refunded through percentage refund workflow.')
            WHERE payment_id = ?");
        $update->execute([$paymentId]);
    }
    $pdo->commit();
    return [
        'ok' => true, 'paymentId' => pay_code($paymentId, 'SLP'),
        'refundPercent' => $percent / 100, 'refundAmount' => $refundCents / 100,
        'refundedTotal' => ($alreadyRefunded + $refundCents) / 100,
        'refundableBalance' => ($remainingCents - $refundCents) / 100,
        'duplicate' => false,
        'message' => 'Refund of ₱' . number_format($refundCents / 100, 2) .
            ' recorded. Payment balances and sales were recalculated.',
    ];
}

function pay_update_status(PDO $pdo, array $data): array {
    $paymentId = pay_id($data['paymentId'] ?? null, 'payment');
    $status = $data['status'] ?? null;
    if (!is_string($status) || !in_array($status, ['Cancelled', 'Refunded'], true)) {
        throw new InvalidArgumentException('Choose Cancelled or Refunded for this payment.');
    }

    $pdo->beginTransaction();
    $findOrder = $pdo->prepare('SELECT order_id FROM payments WHERE payment_id = ?');
    $findOrder->execute([$paymentId]);
    $orderId = $findOrder->fetchColumn();
    if ($orderId === false) throw new InvalidArgumentException('Payment was not found.');

    $lockOrder = $pdo->prepare('SELECT order_id FROM customer_orders WHERE order_id = ? FOR UPDATE');
    $lockOrder->execute([(int)$orderId]);
    if (!$lockOrder->fetchColumn()) throw new InvalidArgumentException('The payment order was not found.');

    $lockPayment = $pdo->prepare('SELECT payment_status, amount FROM payments WHERE payment_id = ? FOR UPDATE');
    $lockPayment->execute([$paymentId]);
    $paymentRow = $lockPayment->fetch(PDO::FETCH_ASSOC);
    if (!$paymentRow) throw new InvalidArgumentException('Payment was not found.');
    $currentStatus = (string)$paymentRow['payment_status'];
    if ($currentStatus === $status) {
        $pdo->commit();
        return ['ok' => true, 'paymentId' => pay_code($paymentId, 'SLP'),
            'message' => 'Payment is already marked ' . strtolower($status) . '.'];
    }
    if ($currentStatus !== 'Successful') {
        throw new InvalidArgumentException('Only successful payments can be cancelled or refunded.');
    }

    if ($status === 'Refunded') {
        $originalCents = pay_cents($paymentRow['amount']);
        $sumRefunds = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payment_refunds WHERE payment_id = ?');
        $sumRefunds->execute([$paymentId]);
        $alreadyRefunded = min($originalCents, pay_cents((string)$sumRefunds->fetchColumn()));
        $remainingCents = $originalCents - $alreadyRefunded;
        if ($remainingCents > 0) {
            $percent = (int) round($remainingCents * 10000 / $originalCents);
            $dataBytes = random_bytes(16);
            $dataBytes[6] = chr((ord($dataBytes[6]) & 15) | 64);
            $dataBytes[8] = chr((ord($dataBytes[8]) & 63) | 128);
            $hex = bin2hex($dataBytes);
            $legacyRefund = $pdo->prepare('INSERT INTO payment_refunds
                (payment_id, request_key, refund_percent, amount) VALUES (?, ?, ?, ?)');
            $legacyRefund->execute([
                $paymentId,
                substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' .
                    substr($hex, 16, 4) . '-' . substr($hex, 20),
                number_format($percent / 100, 2, '.', ''),
                number_format($remainingCents / 100, 2, '.', ''),
            ]);
        }
    }

    $note = $status === 'Refunded'
        ? 'Marked refunded in Payments & Sales.'
        : 'Marked cancelled in Payments & Sales.';
    $update = $pdo->prepare("UPDATE payments SET payment_status = ?,
        remarks = CONCAT_WS(CHAR(10), NULLIF(remarks, ''), ?) WHERE payment_id = ?");
    $update->execute([$status, $note, $paymentId]);
    $pdo->commit();

    return ['ok' => true, 'paymentId' => pay_code($paymentId, 'SLP'),
        'message' => 'Payment marked ' . strtolower($status) . '. Sales and order balances were recalculated.'];
}

try {
    $pdo = sbb_db();
    $pdo->exec("SET time_zone = '+00:00'");
    if ($method === 'GET') pay_read($pdo);
    if (!str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) pay_fail('JSON required.', 415);
    $token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($token === '' || !hash_equals(pay_csrf(), $token)) pay_fail('Security token expired. Refresh the page.', 403);
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || strlen($raw) > 16384) pay_fail('Request too large.');
    $input = json_decode($raw, true);
    if (!is_array($input)) pay_fail('Invalid JSON.');
    if (($input['action'] ?? '') === 'record_payment') pay_out(pay_create($pdo, $input), 201);
    if (($input['action'] ?? '') === 'record_refund') pay_out(pay_create_refund($pdo, $input), 201);
    if (($input['action'] ?? '') === 'update_payment_status') pay_out(pay_update_status($pdo, $input));
    pay_fail('Unknown action.');
} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    pay_fail($e->getMessage(), 422);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    if ($e->getCode() === '23000') pay_fail('Duplicate payment reference or request. Refresh the page.', 409);
    error_log('SBB Payment API: ' . $e->getMessage());
    pay_fail('Could not access payments. Check PHP server terminal.', 500);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('SBB Payment API: ' . $e->getMessage());
    pay_fail('Could not access payments. Check PHP server terminal.', 500);
}
