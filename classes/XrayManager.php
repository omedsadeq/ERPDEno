<?php
/**
 * X-Ray Manager Class
 * سیستەمی زیرەکی کلینیکی ددان
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/S3Uploader.php';
require_once __DIR__ . '/PatientFlow.php';
require_once __DIR__ . '/Notification.php';
require_once __DIR__ . '/CashboxLedger.php';

class XrayManager {
    /** Receivable x-ray debt statuses. 'debt_pending' = awaiting accountant approval — a pending request, not debt (spec §3). */
    public const DEBT_STATUSES = ['debt', 'debt_approved'];

    /** SQL-safe, quoted, comma-joined DEBT_STATUSES list for interpolation into IN (...). */
    public static function debtStatusSqlList(): string {
        return "'" . implode("','", self::DEBT_STATUSES) . "'";
    }

    /**
     * Which requests are a debt NOW. Not the 'completed' ones: the accountant
     * agrees to the debt before the picture is taken, the money is owed from
     * then on, and most requests are never marked completed at all. Only a
     * cancelled request owes nothing.
     */
    public static function debtWhereSql(string $xrAlias = 'xr'): string {
        return "{$xrAlias}.payment_status IN (" . self::debtStatusSqlList() . ") AND {$xrAlias}.status <> 'cancelled'";
    }

    /**
     * SQL expression for the REMAINING debt on one xray_requests row.
     * final_amount is frozen at request time — once a request enters the
     * debt channel, a partial collection recorded in patient_xray_debts
     * shrinks the real remaining balance without ever touching final_amount.
     * Any reader that sums "how much x-ray debt is left" must use this
     * expression instead of a bare SUM(xr.final_amount), or it overstates
     * debt after the first partial collection (review finding).
     *
     * A request with no patient_xray_debts row yet (still awaiting debt
     * collection bookkeeping) counts at its full final_amount — the CASE's
     * NULL branch.
     *
     * REQUIRES the caller to also include remainingAmountJoinSql() (same
     * $xrAlias/$dAlias pair) in the FROM clause — see getOutstandingDebt()
     * below for the canonical usage both helpers were extracted from.
     */
    public static function remainingAmountSql(string $xrAlias = 'xr', string $dAlias = 'pxd'): string {
        return "CASE WHEN {$dAlias}.request_id IS NULL THEN {$xrAlias}.final_amount ELSE {$dAlias}.rem END";
    }

    /**
     * The LEFT JOIN fragment remainingAmountSql()'s $dAlias depends on —
     * append it right after the xray_requests table/alias it joins against.
     * Per-request remaining balance, summed across any 'pending'/'partial'
     * patient_xray_debts rows for that request ('paid' rows contribute 0 —
     * fully collected).
     */
    public static function remainingAmountJoinSql(string $xrAlias = 'xr', string $dAlias = 'pxd'): string {
        return "LEFT JOIN (
                    SELECT request_id,
                           SUM(CASE WHEN status IN ('pending','partial') THEN remaining_amount ELSE 0 END) AS rem
                    FROM patient_xray_debts GROUP BY request_id
                ) {$dAlias} ON {$dAlias}.request_id = {$xrAlias}.id";
    }

    private $db;
    private $uploadDir;
    private $maxFileSize;
    private $allowedExtensions;
    private $s3Uploader;
    private $useS3;
    private $paymentLogUserTable = null;
    private $paymentLogUserTableColumns = [];

    public function __construct() {
        $this->db = Database::getInstance();
        $this->uploadDir = APP_ROOT . '/uploads/xray/';
        $this->maxFileSize = 10 * 1024 * 1024; // 10MB for x-ray images
        $this->allowedExtensions = ['jpg', 'jpeg', 'png', 'pdf'];

        // Check if S3 is configured
        $this->useS3 = !empty($_ENV['S3_ACCESS_KEY'] ?? getenv('S3_ACCESS_KEY'));

        if ($this->useS3) {
            $this->s3Uploader = S3Uploader::getInstance();
        }

        // Create upload directory if it doesn't exist (for local fallback)
        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0755, true);
        }
    }

    // ── The price of a request ─────────────────────────────────────────

    /**
     * The fee the pricing table gives one selection — the one rule for the
     * request form (xray/request.php, which no longer trusts a posted amount),
     * api/xray-pricing.php «compute» and the form's own script.
     *
     *   CBCT: the chosen option's own price; teeth and area do not change it.
     *   Full mouth: its price if set.
     *   A side/arch named in the determine text (left/right/upper/lower): that
     *   price if set; else teeth picked × per_tooth if set.
     *   Otherwise, and whenever nothing more specific is priced, 'single' — the
     *   type's own price (admin/xray-pricing.php «نرخی هەر جۆرێک»).
     *
     * @return array ['mode' => string|null, 'price' => float] — mode null when
     *   nothing is priced for this selection (price 0).
     */
    public static function computePrice(string $type, ?string $cbctOption, bool $fullMouth, string $determineDetails, string $teeth): array
    {
        $rows = Database::getInstance()->fetchAll(
            "SELECT pricing_mode, price FROM xray_pricing WHERE xray_type = :t AND is_active = 1",
            ['t' => $type]
        );
        $priceMap = [];
        foreach ($rows as $r) {
            $priceMap[$r['pricing_mode']] = (float)$r['price'];
        }
        $mode = null;
        $price = 0.0;
        $cbctChosen = $type === 'cbct' && $cbctOption !== null && isset(XRAY_CBCT_OPTIONS[$cbctOption]);
        if ($cbctChosen) {
            if (isset($priceMap['cbct_' . $cbctOption])) {
                $mode = 'cbct_' . $cbctOption;
                $price = $priceMap[$mode];
            }
        } elseif ($fullMouth) {
            if (isset($priceMap['full_mouth'])) {
                $mode = 'full_mouth';
                $price = $priceMap['full_mouth'];
            }
        } else {
            $hint = mb_strtolower(trim($determineDetails));
            $side = null;
            if (str_contains($hint, 'left')) {
                $side = 'left_side';
            } elseif (str_contains($hint, 'right')) {
                $side = 'right_side';
            } elseif (str_contains($hint, 'upper')) {
                $side = 'upper_arch';
            } elseif (str_contains($hint, 'lower')) {
                $side = 'lower_arch';
            }
            $count = count(array_filter(array_map('trim', explode(',', $teeth)), fn($x) => $x !== ''));
            if ($side && isset($priceMap[$side])) {
                $mode = $side;
                $price = $priceMap[$side];
            } elseif ($count > 0 && isset($priceMap['per_tooth'])) {
                $mode = 'per_tooth';
                $price = $priceMap['per_tooth'] * $count;
            }
        }
        if ($mode === null && !$cbctChosen && isset($priceMap['single'])) {
            $mode = 'single';
            $price = $priceMap['single'];
        }
        return ['mode' => $mode, 'price' => (float)round($price)];
    }

    // ── Income helpers ─────────────────────────────────────────────────
    // X-ray money is NOT stored in the `payments` table — cash settlements
    // live in xray_requests and debt collections in xray_debt_payments. The
    // accountant income reports must add these explicitly or X-ray revenue is
    // invisible. Dates are inclusive 'Y-m-d' strings; pass null for all-time.

    /** Cash income from fully-paid X-ray requests in the range. */
    public function getCashIncome($dateFrom = null, $dateTo = null) {
        $sql = "SELECT COALESCE(SUM(final_amount),0) AS t FROM xray_requests WHERE payment_status = 'paid'";
        // Requests that went through the debt channel are settled row-by-row in
        // xray_debt_payments and counted by getDebtCollected(); counting their
        // final_amount here too would double the income on the payoff day.
        if ($this->db->tableExists('patient_xray_debts')) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM patient_xray_debts pxd WHERE pxd.request_id = xray_requests.id)";
        }
        $params = [];
        if ($dateFrom) { $sql .= " AND DATE(COALESCE(paid_at, created_at)) >= :df"; $params['df'] = $dateFrom; }
        if ($dateTo)   { $sql .= " AND DATE(COALESCE(paid_at, created_at)) <= :dt"; $params['dt'] = $dateTo; }
        return (float)($this->db->fetch($sql, $params)['t'] ?? 0);
    }

    /** Money actually collected against X-ray debts in the range. */
    public function getDebtCollected($dateFrom = null, $dateTo = null) {
        if (!$this->db->tableExists('xray_debt_payments')) {
            return 0.0;
        }
        $sql = "SELECT COALESCE(SUM(amount),0) AS t FROM xray_debt_payments WHERE 1=1";
        $params = [];
        if ($dateFrom) { $sql .= " AND DATE(created_at) >= :df"; $params['df'] = $dateFrom; }
        if ($dateTo)   { $sql .= " AND DATE(created_at) <= :dt"; $params['dt'] = $dateTo; }
        return (float)($this->db->fetch($sql, $params)['t'] ?? 0);
    }

    /** Total X-ray income (cash + debt collections) in the range. */
    public function getIncome($dateFrom = null, $dateTo = null) {
        return $this->getCashIncome($dateFrom, $dateTo) + $this->getDebtCollected($dateFrom, $dateTo);
    }

    /** X-ray income grouped by month: ['YYYY-MM' => total] since $startDate. */
    public function getMonthlyIncome($startDate) {
        $out = [];
        $sql = "SELECT DATE_FORMAT(COALESCE(paid_at, created_at),'%Y-%m') AS m, COALESCE(SUM(final_amount),0) AS t
                FROM xray_requests
                WHERE payment_status = 'paid' AND COALESCE(paid_at, created_at) >= :start";
        if ($this->db->tableExists('patient_xray_debts')) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM patient_xray_debts pxd WHERE pxd.request_id = xray_requests.id)";
        }
        $sql .= " GROUP BY m";
        foreach ($this->db->fetchAll($sql, ['start' => $startDate]) as $r) {
            $out[$r['m']] = ($out[$r['m']] ?? 0) + (float)$r['t'];
        }
        if ($this->db->tableExists('xray_debt_payments')) {
            $rows = $this->db->fetchAll(
                "SELECT DATE_FORMAT(created_at,'%Y-%m') AS m, COALESCE(SUM(amount),0) AS t
                 FROM xray_debt_payments WHERE created_at >= :start GROUP BY m",
                ['start' => $startDate]
            );
            foreach ($rows as $r) {
                $out[$r['m']] = ($out[$r['m']] ?? 0) + (float)$r['t'];
            }
        }
        return $out;
    }

    /**
     * Total outstanding X-ray debt across all patients. Partial collections
     * recorded in patient_xray_debts reduce the total (remaining_amount), and
     * cancelled requests are excluded; requests still awaiting debt approval
     * (no debt record yet) count at full value.
     */
    public function getOutstandingDebt() {
        if ($this->db->tableExists('patient_xray_debts')) {
            $sql = "SELECT COALESCE(SUM(" . self::remainingAmountSql('xr', 'pxd') . "),0) AS t
                    FROM xray_requests xr
                    " . self::remainingAmountJoinSql('xr', 'pxd') . "
                    WHERE " . self::debtWhereSql('xr');
        } else {
            $sql = "SELECT COALESCE(SUM(xr.final_amount),0) AS t FROM xray_requests xr
                    WHERE " . self::debtWhereSql('xr');
        }
        return (float)($this->db->fetch($sql)['t'] ?? 0);
    }

    /**
     * Generate unique request number
     */
    private function generateRequestNumber() {
        $year = date('Y');
        $month = date('m');
        $prefix = "XR{$year}{$month}";

        $sql = "SELECT MAX(CAST(SUBSTRING(request_number, 9) AS UNSIGNED)) as max_num
                FROM xray_requests WHERE request_number LIKE :prefix";
        $result = $this->db->fetch($sql, ['prefix' => $prefix . '%']);
        $nextNum = ($result['max_num'] ?? 0) + 1;

        return $prefix . str_pad($nextNum, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Create new X-Ray request
     */
    public function createRequest($data) {
        $data['request_number'] = $this->generateRequestNumber();
        $data['status'] = 'pending';

        // The route is a function of the payment type, decided here rather than
        // trusted from the caller. A request the patient is not paying for has
        // no accountant stage at all — there is nothing to collect and nothing
        // to approve — so it must reach the x-ray department directly.
        //
        // Being explicit matters twice over: xray_requests.request_status has
        // DEFAULT 'pending_accountant' (accountant/update_xray_full_workflow.sql:3),
        // so ANY caller that omits the field silently parks the request in the
        // accountant queue; and the PatientFlow::syncFromXray() call below is
        // gated on this field, so an omitted status also leaves the patient
        // standing in the wrong place in the waiting room.
        if (($data['payment_type'] ?? '') === 'dont_cash') {
            $data['request_status'] = 'pending_xray';
            $data['payment_status'] = 'not_required';
        } elseif (empty($data['request_status'])) {
            $data['request_status'] = 'pending_accountant';
        }

        try {
            $this->db->beginTransaction();

            $requestId = $this->db->insert('xray_requests', $data);

            // Create notification for Accountant/Admin users
            $this->notifyXrayDepartment($requestId);

            $this->db->commit();

            // Mirror the initial route (accountant vs x-ray) onto the waiting-room
            // queue. If the patient has no check-in today, syncFromXray registers
            // them in the waiting room so they are called in turn — free (dont_cash)
            // requests queue at x-ray, paid/debt ones at the accountant first.
            if (!empty($data['request_status'])) {
                PatientFlow::syncFromXray(
                    (int)($data['patient_id'] ?? 0),
                    $data['request_status'],
                    isset($data['requested_by']) ? (int)$data['requested_by'] : null,
                    'X-Ray request ' . $data['request_number'],
                    isset($data['requested_by']) ? (int)$data['requested_by'] : null
                );
            }

            return [
                'success' => true,
                'request_id' => $requestId,
                'request_number' => $data['request_number']
            ];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Update X-Ray request
     */
    public function updateRequest($id, $data) {
        try {
            $data['updated_at'] = date('Y-m-d H:i:s');
            $this->db->update('xray_requests', $data, 'id = :id', ['id' => $id]);
            return ['success' => true];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Update request status
     */
    public function updateStatus($id, $status, $userId = null) {
        $data = ['status' => $status];

        if ($status === 'completed') {
            $data['completed_by'] = $userId;
            $data['completed_at'] = date('Y-m-d H:i:s');
        }

        return $this->updateRequest($id, $data);
    }

    /**
     * Legacy status mirrors the detailed workflow state for older pages.
     */
    private function getLegacyStatusForWorkflow($requestStatus) {
        if ($requestStatus === 'completed') {
            return 'completed';
        }
        if ($requestStatus === 'cancelled') {
            return 'cancelled';
        }
        if ($requestStatus === 'in_xray' || $requestStatus === 'in_progress') {
            return 'in_progress';
        }
        return 'pending';
    }

    /**
     * Central workflow transition with history tracking.
     */
    public function transitionWorkflow($requestId, $newRequestStatus, $newPaymentStatus, $actionType, $actionNote, $userId, $role, array $extraData = []) {
        $requestId = intval($requestId);
        if ($requestId <= 0) {
            return ['success' => false, 'message' => 'Invalid request ID'];
        }

        try {
            $this->db->beginTransaction();
            $request = $this->db->fetch(
                "SELECT id, patient_id, requested_by, request_status, payment_status FROM xray_requests WHERE id = :id FOR UPDATE",
                ['id' => $requestId]
            );

            if (!$request) {
                $this->db->rollback();
                return ['success' => false, 'message' => 'X-Ray request not found'];
            }

            $oldRequestStatus = $request['request_status'] ?? null;
            $oldPaymentStatus = $request['payment_status'] ?? null;
            $effectivePaymentStatus = $newPaymentStatus === null ? $oldPaymentStatus : $newPaymentStatus;

            $data = array_merge([
                'request_status' => $newRequestStatus,
                'payment_status' => $effectivePaymentStatus,
                'status' => $this->getLegacyStatusForWorkflow($newRequestStatus),
                'last_updated_at' => date('Y-m-d H:i:s')
            ], $extraData);

            $this->db->update('xray_requests', $data, 'id = :id', ['id' => $requestId]);
            $this->logHistory(
                $requestId,
                $oldRequestStatus,
                $newRequestStatus,
                $oldPaymentStatus,
                $effectivePaymentStatus,
                $actionType,
                $actionNote,
                $userId,
                $role
            );

            if ($newRequestStatus === 'pending_xray') {
                $this->notifyXrayDepartmentToScan($requestId);
            } elseif ($newRequestStatus === 'completed') {
                $this->notifyCompletedRequest($requestId);
            }

            // Keep the waiting-room queue in sync with the x-ray stage (creates
            // the waiting-room entry when the patient has no check-in today)
            PatientFlow::syncFromXray(
                (int)($request['patient_id'] ?? 0),
                $newRequestStatus,
                $userId ? (int)$userId : null,
                trim($actionType . ($actionNote !== '' && $actionNote !== null ? ': ' . $actionNote : '')),
                !empty($request['requested_by']) ? (int)$request['requested_by'] : null
            );
            CashboxLedger::capture('xray', $requestId, (int)$userId, 'جوڵەی نەقدی ئێکسڕەی: ' . (string)$actionNote);
            $this->db->commit();
            return ['success' => true];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /** The X-ray types, as the clinic names them (xray_requests.xray_type). */
    public const TYPES = ['panoramic' => 'OPG (Panoramic)', 'cbct' => 'CBCT', 'cephalometric' => 'Ceph', 'periapical' => 'P.A'];

    /**
     * «ڕێکەوت و کاتی پارەدان» as typed (Y-m-d H:i, or the browser's Y-m-dTH:i)
     * → 'Y-m-d H:i:00'; null when empty. Never in the future: the money date
     * is the day the patient really paid, which may be before the accountant
     * approved it — never after today.
     */
    public static function parseMoneyDate($raw, string $what = 'پارەدان'): ?string
    {
        $raw = trim(str_replace('T', ' ', (string)$raw));
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $raw .= ' 12:00';
        }
        $d = DateTime::createFromFormat('!Y-m-d H:i', substr($raw, 0, 16));
        if (!$d || $d->format('Y-m-d H:i') !== substr($raw, 0, 16) || $d->format('Y') < '2000') {
            throw new InvalidArgumentException('ڕێکەوت و کاتی ' . $what . ' نادروستە');
        }
        if ($d->getTimestamp() > time() + 60) {
            throw new InvalidArgumentException('ڕێکەوتی ' . $what . ' نابێت لە داهاتوودا بێت');
        }
        return $d->format('Y-m-d H:i:00');
    }

    /**
     * $paidAt: when the patient really paid (parseMoneyDate), if not now — the
     * cash counts on that day; the approval itself is still stamped now.
     */
    public function approvePaymentAndSendToXray($requestId, $userId, $role, $note = '', ?string $paidAt = null) {
        $now = date('Y-m-d H:i:s');
        $result = $this->transitionWorkflow($requestId, 'pending_xray', 'paid', 'payment_collected', $note, $userId, $role, [
            'accountant_id' => $userId,
            'accountant_approved_at' => $now,
            'paid_at' => $paidAt ?: $now,
            'paid_by' => $userId,
            'settled_at' => $now,
            'settled_by' => $userId,
            'xray_received_at' => $now
        ]);

        if (!empty($result['success'])) {
            try {
                $request = $this->getById($requestId);
                if ($request) {
                    $finalAmount = floatval($request['final_amount'] ?: $request['amount']);
                    $this->logPaymentAction($requestId, 'paid_cash', [
                        'original_amount' => $request['original_amount'] ?: $request['amount'],
                        'discount_amount' => $request['discount_amount'],
                        'final_amount' => $finalAmount,
                        'notes' => $note
                    ], $userId);
                }
            } catch (Exception $e) {
                // Workflow history is the primary audit trail; payment logs are best-effort here.
            }
        }

        return $result;
    }

    public function approveDebtAndSendToXray($requestId, $userId, $role, $note = '') {
        $now = date('Y-m-d H:i:s');
        $result = $this->transitionWorkflow($requestId, 'pending_xray', 'debt_approved', 'debt_approved', $note, $userId, $role, [
            'accountant_id' => $userId,
            'accountant_approved_at' => $now,
            'settled_at' => $now,
            'settled_by' => $userId,
            'xray_received_at' => $now
        ]);

        if (!empty($result['success'])) {
            try {
                $request = $this->getById($requestId);
                if ($request) {
                    $finalAmount = floatval($request['final_amount'] ?: $request['amount']);
                    $this->logPaymentAction($requestId, 'paid_debt', [
                        'original_amount' => $request['original_amount'] ?: $request['amount'],
                        'discount_amount' => $request['discount_amount'],
                        'final_amount' => $finalAmount,
                        'notes' => $note
                    ], $userId);
                }
            } catch (Exception $e) {
                // Workflow history is the primary audit trail; payment logs are best-effort here.
            }
        }

        return $result;
    }

    /**
     * پەسەندکردن بە پارەی بەشەکی — the accountant takes SOME of the fee at the
     * counter and the rest stays on the patient as x-ray debt.
     *
     * Deliberately NOT a new money channel: it writes the exact same two rows
     * the existing debt-collection path writes (DebtPayment::applyXrayPayment) —
     * one patient_xray_debts row carrying the remainder, one xray_debt_payments
     * row carrying the cash — so every existing reader already handles it:
     *   - accountant/financial-summary.php counts the cash through
     *     xray_debt_payments (its "xray cash" figure is deliberately blind to
     *     any request that has a patient_xray_debts row, so nothing is
     *     double-counted);
     *   - XrayManager::remainingAmountSql() (and therefore PatientFinance's
     *     net_debt, the statement page and xray/receipt.php) reads the
     *     remainder from patient_xray_debts.remaining_amount, never from the
     *     frozen final_amount;
     *   - paying the rest later through the normal debt screen closes the same
     *     row and flips payment_status to 'paid' via markDebtSettled().
     *
     * final_amount is never mutated here — same single-writer rule for
     * financial totals the debt path already follows.
     *
     * @param float $receivedAmount cash taken now; must be > 0 and < final.
     */
    public function approvePartialAndSendToXray($requestId, $receivedAmount, $userId, $role, $note = '', ?string $paidAt = null) {
        $requestId = intval($requestId);
        $received = round(max(0, floatval($receivedAmount)), 2);

        $request = $this->getById($requestId);
        if (!$request) {
            return ['success' => false, 'message' => 'داواکاری نەدۆزرایەوە'];
        }
        $final = round(floatval($request['final_amount'] ?: $request['amount']), 2);
        if ($final <= 0.009) {
            return ['success' => false, 'message' => 'ئەم داواکارییە بڕی پارەی نییە'];
        }
        if ($received <= 0.009 || $received >= $final - 0.009) {
            return ['success' => false, 'message' => 'بڕی وەرگیراو دەبێت لە نێوان سفر و کۆی کۆتایی بێت'];
        }
        if (!$this->db->tableExists('patient_xray_debts') || !$this->db->tableExists('xray_debt_payments')) {
            return ['success' => false, 'message' => 'تۆمارکردنی قەرزی ئێکسڕەی لەم داتابەیسەدا بەردەست نییە'];
        }

        $now = date('Y-m-d H:i:s');
        $remaining = round($final - $received, 2);

        // One transaction over BOTH the money rows and the workflow move (the
        // Database class nests via savepoints), so this can never leave cash
        // recorded against a request that stayed in the queue, or the reverse.
        $this->db->beginTransaction();
        try {
            if ($this->db->fetch("SELECT id FROM patient_xray_debts WHERE request_id = :id", ['id' => $requestId])) {
                throw new Exception('پێشتر قەرزێک بۆ ئەم داواکارییە تۆمارکراوە');
            }

            $debtId = $this->db->insert('patient_xray_debts', [
                'patient_id'       => $request['patient_id'],
                'request_id'       => $requestId,
                'amount'           => $final,
                'remaining_amount' => $remaining,
                'status'           => 'partial',
                'notes'            => $note !== '' ? $note : null,
                'created_at'       => $paidAt ?: $now,
            ]);

            // the cash taken, on the day the patient paid it
            $this->db->insert('xray_debt_payments', [
                'debt_id'        => $debtId,
                'amount'         => $received,
                'payment_method' => 'cash',
                'received_by'    => $userId,
                'notes'          => 'وەرگیراو لە کاتی پەسەندکردن' . ($note !== '' ? ' — ' . $note : ''),
                'created_at'     => $paidAt ?: $now,
            ]);

            $result = $this->transitionWorkflow($requestId, 'pending_xray', 'debt_approved', 'debt_approved', $note, $userId, $role, [
                'accountant_id' => $userId,
                'accountant_approved_at' => $now,
                'settled_at' => $now,
                'settled_by' => $userId,
                'xray_received_at' => $now
            ]);
            if (empty($result['success'])) {
                throw new Exception($result['message'] ?? 'کردارەکە جێبەجێ نەکرا');
            }

            $this->logPaymentAction($requestId, 'paid_debt', [
                'original_amount' => $request['original_amount'] ?: $request['amount'],
                'discount_amount' => $request['discount_amount'],
                'final_amount'    => $final,
                'notes'           => 'وەرگیراو: ' . $received . ' — ماوە: ' . $remaining
                                     . ($note !== '' ? ' — ' . $note : '')
            ], $userId);

            $this->db->commit();
            return ['success' => true, 'debt_id' => $debtId, 'received' => $received, 'remaining' => $remaining];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Correct an APPROVED X-ray's money in place — the price, the discount and
     * how much was taken at the counter — while it stays approved: the
     * request status (the X-ray room's own workflow), accountant_approved_at,
     * the accountant and settled_at are never written, so it keeps its place
     * and date in the Approval Center's پەسەندکراو list.
     *
     * X-ray money lives in three places (see getCashIncome/getDebtCollected
     * and approvePartialAndSendToXray), and the corrected figures are
     * re-expressed in whichever one fits, exactly as a fresh settlement would:
     *   - all of it taken at the counter → CASH: payment_status 'paid', no
     *     debt row; income is final_amount on its original paid_at day;
     *   - nothing taken                  → DEBT: 'debt_approved', no debt
     *     row; what is owed is final_amount itself;
     *   - part taken, or anything already collected later → the DEBT CHANNEL:
     *     one patient_xray_debts row (amount = final, remaining = what is
     *     left) and the counter cash as the approval-time xray_debt_payments
     *     row, dated at accountant_approved_at so it stays on the original day.
     * Collections made AFTER approval are never touched — they are real money
     * — and the corrected price may not fall below them.
     *
     * A free (not_required) or refunded request has no money to correct here.
     * Gated on Settings::allowEditApprovedInvoice(); callers own the role check.
     *
     * The money's DATE may be corrected too (paid_at): the day the counter
     * cash counts on — paid_at for a cash request, the approval-time
     * xray_debt_payments row for a part-paid one. accountant_approved_at is
     * never moved: it is when the accountant really approved it.
     *
     * @param array $fields new_amount, discount_amount, discount_reason,
     *                      received_amount, paid_at, note — each optional
     */
    public function editApprovedSettlement($requestId, array $fields, $userId, $role) {
        require_once __DIR__ . '/Settings.php';
        require_once __DIR__ . '/AuditLog.php';
        if (!Settings::allowEditApprovedInvoice()) {
            return ['success' => false, 'message' => 'دەستکاریکردنی تۆماری پەسەندکراو ناچالاکە — لە ڕێکخستنەکان چالاکی بکە'];
        }
        $requestId = intval($requestId);
        $userId = intval($userId);
        $note = trim((string)($fields['note'] ?? ''));
        $hasDebtTables = $this->db->tableExists('patient_xray_debts') && $this->db->tableExists('xray_debt_payments');

        $this->db->beginTransaction();
        try {
            $r = $this->db->fetch("SELECT * FROM xray_requests WHERE id = :id FOR UPDATE", ['id' => $requestId]);
            if (!$r) {
                throw new RuntimeException('داواکاری نەدۆزرایەوە');
            }
            $decided = !empty($r['accountant_approved_at'])
                && !in_array($r['request_status'], ['pending_accountant', 'returned_to_accountant', 'cancelled'], true);
            if (!$decided) {
                throw new RuntimeException('تەنها داواکاری پەسەندکراو بەم شێوەیە دەگۆڕدرێت');
            }
            $oldPayStatus = (string)$r['payment_status'];
            if (!in_array($oldPayStatus, ['paid', 'debt', 'debt_approved'], true)) {
                throw new RuntimeException('ئەم داواکارییە بێ بەرامبەرە یان پارەکەی گەڕێندراوەتەوە — پارەکەی لێرە ناگۆڕدرێت');
            }

            // ── the corrected price ────────────────────────────────────────
            $base = round((float)($r['amount'] ?? 0), 2);
            if (array_key_exists('new_amount', $fields) && $fields['new_amount'] !== '' && $fields['new_amount'] !== null) {
                if (!is_numeric($fields['new_amount']) || (float)$fields['new_amount'] < 0) {
                    throw new InvalidArgumentException('بڕی نادروست');
                }
                $base = round((float)$fields['new_amount'], 2);
            }
            $discount = round((float)($r['discount_amount'] ?? 0), 2);
            if (array_key_exists('discount_amount', $fields) && $fields['discount_amount'] !== '' && $fields['discount_amount'] !== null) {
                if (!is_numeric($fields['discount_amount']) || (float)$fields['discount_amount'] < 0) {
                    throw new InvalidArgumentException('داشکاندنی نادروست');
                }
                $discount = round((float)$fields['discount_amount'], 2);
            }
            if ($discount > $base + 0.009) {
                throw new InvalidArgumentException('داشکاندن نابێت لە نرخی سەرەتایی زیاتر بێت');
            }
            $final = round($base - $discount, 2);
            if ($final <= 0.009) {
                throw new InvalidArgumentException('کۆی کۆتایی دەبێت لە سفر زیاتر بێت');
            }
            $discountReason = array_key_exists('discount_reason', $fields)
                ? (trim((string)$fields['discount_reason']) !== '' ? trim((string)$fields['discount_reason']) : null)
                : ($r['discount_reason'] ?? null);

            // ── the money already on it ────────────────────────────────────
            $debts = $hasDebtTables
                ? $this->db->fetchAll("SELECT * FROM patient_xray_debts WHERE request_id = :id FOR UPDATE", ['id' => $requestId])
                : [];
            if (count($debts) > 1) {
                throw new RuntimeException('ئەم داواکارییە زیاتر لە یەک تۆماری قەرزی هەیە — ناتوانرێت لێرە بگۆڕدرێت');
            }
            $debt = $debts[0] ?? null;
            $approvalRow = null;
            $later = 0.0;
            $lastLaterAt = null;
            if ($debt) {
                foreach ($this->db->fetchAll(
                    "SELECT * FROM xray_debt_payments WHERE debt_id = :d ORDER BY id FOR UPDATE",
                    ['d' => (int)$debt['id']]
                ) as $p) {
                    if ($approvalRow === null && strpos((string)$p['notes'], 'وەرگیراو لە کاتی پەسەندکردن') === 0) {
                        $approvalRow = $p;
                    } else {
                        $later = round($later + (float)$p['amount'], 2);
                        $lastLaterAt = max((string)$lastLaterAt, (string)$p['created_at']);
                    }
                }
            }
            // The day the counter cash counts on, and the one asked for.
            $oldMoneyAt = (string)($r['paid_at'] ?: ($approvalRow['created_at'] ?? null) ?: $r['accountant_approved_at']);
            $moneyAt = $oldMoneyAt;
            if (array_key_exists('paid_at', $fields)) {
                $asked = self::parseMoneyDate($fields['paid_at']);
                if ($asked !== null && substr($asked, 0, 16) !== substr($oldMoneyAt, 0, 16)) {
                    $moneyAt = $asked;
                }
            }
            $moneyMoved = $moneyAt !== $oldMoneyAt;

            $oldFinal = round((float)($r['final_amount'] ?: $r['amount']), 2);
            if ($debt) {
                $oldReceived = $approvalRow ? round((float)$approvalRow['amount'], 2) : 0.0;
            } else {
                $oldReceived = $oldPayStatus === 'paid' ? $oldFinal : 0.0;
            }

            // Not told otherwise, the counter cash keeps its MEANING: a
            // request that was fully paid stays fully paid at the new price,
            // anything else keeps its amount (capped by the new price).
            $received = ($oldReceived >= $oldFinal - 0.009 && $oldFinal > 0.009)
                ? max(0, round($final - $later, 2))
                : min($oldReceived, max(0, round($final - $later, 2)));
            if (array_key_exists('received_amount', $fields) && $fields['received_amount'] !== '' && $fields['received_amount'] !== null) {
                if (!is_numeric($fields['received_amount']) || (float)$fields['received_amount'] < 0) {
                    throw new InvalidArgumentException('بڕی وەرگیراوی نادروست');
                }
                $received = round((float)$fields['received_amount'], 2);
            }
            if ($received + $later > $final + 0.009) {
                throw new InvalidArgumentException($later > 0.009
                    ? 'بڕی وەرگیراو و پارەی دواتر کۆکراوە (' . number_format($later) . ') لە کۆی کۆتایی زیاترن'
                    : 'بڕی وەرگیراو لە کۆی کۆتایی زیاترە');
            }
            $remaining = round(max(0, $final - $received - $later), 2);

            // ── re-express it ──────────────────────────────────────────────
            $approvalAt = $r['accountant_approved_at'];
            $counterBy = (int)($r['accountant_id'] ?: $userId);
            $changes = [
                'amount'          => $base,
                'original_amount' => $base,
                'discount_amount' => $discount,
                'discount_reason' => $discountReason,
                'final_amount'    => $final,
            ];

            if ($later <= 0.009 && $remaining <= 0.009) {
                // CASH — all of it taken at the counter.
                if ($debt) {
                    if ($approvalRow) {
                        $this->db->delete('xray_debt_payments', 'id = :id', ['id' => (int)$approvalRow['id']]);
                    }
                    $this->db->delete('patient_xray_debts', 'id = :id', ['id' => (int)$debt['id']]);
                }
                $changes['payment_status'] = 'paid';
                $changes['paid_at'] = $moneyAt;
                $changes['paid_by'] = $r['paid_by'] ?: $counterBy;
            } elseif ($later <= 0.009 && $received <= 0.009) {
                // DEBT — nothing taken; final_amount itself is what is owed.
                if ($debt) {
                    if ($approvalRow) {
                        $this->db->delete('xray_debt_payments', 'id = :id', ['id' => (int)$approvalRow['id']]);
                    }
                    $this->db->delete('patient_xray_debts', 'id = :id', ['id' => (int)$debt['id']]);
                }
                $changes['payment_status'] = 'debt_approved';
                $changes['paid_at'] = null;
                $changes['paid_by'] = null;
            } else {
                // DEBT CHANNEL — part taken, and/or collected later.
                if (!$hasDebtTables) {
                    throw new RuntimeException('تۆمارکردنی قەرزی ئێکسڕەی لەم داتابەیسەدا بەردەست نییە');
                }
                $debtStatus = $remaining <= 0.009 ? 'paid' : 'partial';
                if ($debt) {
                    $this->db->update('patient_xray_debts', [
                        'amount' => $final, 'remaining_amount' => $remaining, 'status' => $debtStatus,
                    ], 'id = :id', ['id' => (int)$debt['id']]);
                    $debtId = (int)$debt['id'];
                } else {
                    $debtId = (int)$this->db->insert('patient_xray_debts', [
                        'patient_id' => $r['patient_id'], 'request_id' => $requestId,
                        'amount' => $final, 'remaining_amount' => $remaining, 'status' => $debtStatus,
                        'notes' => $note !== '' ? $note : null, 'created_at' => $moneyAt,
                    ]);
                }
                if ($received > 0.009) {
                    if ($approvalRow) {
                        $this->db->update('xray_debt_payments', ['amount' => $received] + ($moneyMoved ? ['created_at' => $moneyAt] : []),
                            'id = :id', ['id' => (int)$approvalRow['id']]);
                    } else {
                        // Dated on the money's day, where the cash really came in.
                        $this->db->insert('xray_debt_payments', [
                            'debt_id' => $debtId, 'amount' => $received, 'payment_method' => 'cash',
                            'received_by' => $counterBy, 'notes' => 'وەرگیراو لە کاتی پەسەندکردن',
                            'created_at' => $moneyAt,
                        ]);
                    }
                } elseif ($approvalRow) {
                    $this->db->delete('xray_debt_payments', 'id = :id', ['id' => (int)$approvalRow['id']]);
                }
                if ($remaining <= 0.009) {
                    $changes['payment_status'] = 'paid';
                    // Settled by money that already came in — its latest day.
                    $changes['paid_at'] = $r['paid_at'] ?: ($lastLaterAt ?: $moneyAt);
                    $changes['paid_by'] = $r['paid_by'] ?: $counterBy;
                } else {
                    $changes['payment_status'] = 'debt_approved';
                    $changes['paid_at'] = null;
                    $changes['paid_by'] = null;
                }
            }

            $before = array_intersect_key($r, $changes) + ['received_at_counter' => $oldReceived, 'money_at' => $oldMoneyAt];
            $after = $changes + ['received_at_counter' => $received, 'collected_later' => $later, 'remaining' => $remaining,
                                 'money_at' => $moneyAt];
            $unchanged = true;
            foreach ($changes as $k => $v) {
                $old = $r[$k] ?? null;
                $same = (is_numeric($old) && is_numeric($v)) ? abs((float)$old - (float)$v) < 0.005 : (string)$old === (string)$v;
                if (!$same) { $unchanged = false; break; }
            }
            if ($unchanged && !$moneyMoved && abs($oldReceived - $received) < 0.005) {
                $this->db->rollback();
                return ['success' => true, 'unchanged' => true];
            }

            $changes['last_updated_at'] = date('Y-m-d H:i:s');
            $this->db->update('xray_requests', $changes, 'id = :id', ['id' => $requestId]);
            $this->logHistory(
                $requestId, $r['request_status'], $r['request_status'], $oldPayStatus, $changes['payment_status'],
                'accountant_edited',
                'کۆی کۆتایی: ' . number_format($oldFinal) . ' → ' . number_format($final)
                    . ' — وەرگیراو: ' . number_format($oldReceived) . ' → ' . number_format($received)
                    . ($moneyMoved ? ' — ڕێکەوتی پارە: ' . substr($oldMoneyAt, 0, 16) . ' → ' . substr($moneyAt, 0, 16) : '')
                    . ($note !== '' ? ' — ' . $note : ''),
                $userId, $role
            );
            AuditLog::log('xray_approved_edited', 'xray_requests', $requestId, $before, $after + ['note' => $note], $userId);
            CashboxLedger::capture('xray', (int)$requestId, (int)$userId, 'دەستکاری نەقدی ئێکسڕەی');
            $this->db->commit();
            return ['success' => true, 'final_amount' => $final, 'received' => $received, 'remaining' => $remaining];
        } catch (Throwable $e) {
            $this->db->rollback();
            if ($e instanceof PDOException) {
                error_log('XrayManager::editApprovedSettlement failed: ' . $e->getMessage());
                return ['success' => false, 'message' => 'هەڵەیەک ڕوویدا، دووبارە هەوڵبدەرەوە'];
            }
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Correct an APPROVED X-ray's own details in place — the request's date,
     * its type and its note — while it stays approved (the money is
     * editApprovedSettlement's). Any approved request, free ones too.
     * Gated on Settings::allowEditApprovedInvoice(); callers own the role check.
     *
     * @param array $fields requested_at, xray_type, notes — each optional
     */
    public function editApprovedDetails($requestId, array $fields, $userId, $role) {
        require_once __DIR__ . '/Settings.php';
        require_once __DIR__ . '/AuditLog.php';
        if (!Settings::allowEditApprovedInvoice()) {
            return ['success' => false, 'message' => 'دەستکاریکردنی تۆماری پەسەندکراو ناچالاکە — لە ڕێکخستنەکان چالاکی بکە'];
        }
        $requestId = intval($requestId);
        $this->db->beginTransaction();
        try {
            $r = $this->db->fetch("SELECT * FROM xray_requests WHERE id = :id FOR UPDATE", ['id' => $requestId]);
            if (!$r) {
                throw new RuntimeException('داواکاری نەدۆزرایەوە');
            }
            $decided = !empty($r['accountant_approved_at'])
                && !in_array($r['request_status'], ['pending_accountant', 'returned_to_accountant', 'cancelled'], true);
            if (!$decided) {
                throw new RuntimeException('تەنها داواکاری پەسەندکراو بەم شێوەیە دەگۆڕدرێت');
            }
            $changes = [];
            if (array_key_exists('requested_at', $fields)) {
                $at = self::parseMoneyDate($fields['requested_at'], 'داواکاری');
                if ($at !== null && substr($at, 0, 16) !== substr((string)$r['created_at'], 0, 16)) {
                    $changes['created_at'] = $at;
                }
            }
            if (array_key_exists('xray_type', $fields) && (string)$fields['xray_type'] !== '') {
                if (!isset(self::TYPES[$fields['xray_type']])) {
                    throw new InvalidArgumentException('جۆری ئێکسڕەی نادروستە');
                }
                if ($fields['xray_type'] !== $r['xray_type']) {
                    $changes['xray_type'] = $fields['xray_type'];
                }
            }
            if (array_key_exists('notes', $fields)) {
                $notes = trim((string)$fields['notes']);
                if ($notes !== trim((string)($r['notes'] ?? ''))) {
                    $changes['notes'] = $notes !== '' ? $notes : null;
                }
            }
            if (!$changes) {
                $this->db->rollback();
                return ['success' => true, 'unchanged' => true];
            }
            $said = [];
            if (isset($changes['created_at'])) {
                $said[] = 'ڕێکەوتی داواکاری: ' . substr((string)$r['created_at'], 0, 16) . ' → ' . substr($changes['created_at'], 0, 16);
            }
            if (isset($changes['xray_type'])) {
                $said[] = 'جۆر: ' . (self::TYPES[$r['xray_type']] ?? $r['xray_type']) . ' → ' . self::TYPES[$changes['xray_type']];
            }
            if (array_key_exists('notes', $changes)) {
                $said[] = 'تێبینی گۆڕدرا';
            }
            $this->db->update('xray_requests', $changes + ['last_updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $requestId]);
            $this->logHistory($requestId, $r['request_status'], $r['request_status'], $r['payment_status'], $r['payment_status'],
                'accountant_edited_details', implode(' — ', $said), $userId, $role);
            AuditLog::log('xray_approved_details_edited', 'xray_requests', $requestId,
                array_intersect_key($r, $changes), $changes, (int)$userId);
            $this->db->commit();
            return ['success' => true, 'changed' => array_keys($changes)];
        } catch (Throwable $e) {
            $this->db->rollback();
            if ($e instanceof PDOException) {
                error_log('XrayManager::editApprovedDetails failed: ' . $e->getMessage());
                return ['success' => false, 'message' => 'هەڵەیەک ڕوویدا، دووبارە هەوڵبدەرەوە'];
            }
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * READ-ONLY view of an approved X-ray's money, in the terms
     * editApprovedSettlement() edits: what was taken at the counter when it
     * was approved, what has been collected on it since, and what is left.
     * The Approval Center prefills its «تەعدیل» form from this, so the form
     * and the server always start from the same reading.
     */
    public function approvedMoneyState($requestId) {
        $r = $this->db->fetch("SELECT * FROM xray_requests WHERE id = :id", ['id' => intval($requestId)]);
        if (!$r) {
            return null;
        }
        $final = round((float)($r['final_amount'] ?: $r['amount']), 2);
        $received = 0.0;
        $later = 0.0;
        $moneyAt = $r['paid_at'] ?: null;
        $debt = ($this->db->tableExists('patient_xray_debts') && $this->db->tableExists('xray_debt_payments'))
            ? $this->db->fetch("SELECT * FROM patient_xray_debts WHERE request_id = :id ORDER BY id LIMIT 1", ['id' => (int)$r['id']])
            : null;
        if ($debt) {
            $seenApproval = false;
            foreach ($this->db->fetchAll("SELECT amount, notes, created_at FROM xray_debt_payments WHERE debt_id = :d ORDER BY id", ['d' => (int)$debt['id']]) as $p) {
                if (!$seenApproval && strpos((string)$p['notes'], 'وەرگیراو لە کاتی پەسەندکردن') === 0) {
                    $received = round((float)$p['amount'], 2);
                    $moneyAt = $p['created_at'];
                    $seenApproval = true;
                } else {
                    $later = round($later + (float)$p['amount'], 2);
                }
            }
        } elseif ($r['payment_status'] === 'paid') {
            $received = $final;
        }
        return [
            'final'     => $final,
            'received'  => $received,
            'later'     => $later,
            'remaining' => round(max(0, $final - $received - $later), 2),
            'editable'  => in_array($r['payment_status'], ['paid', 'debt', 'debt_approved'], true),
            // the day the counter cash counts on (null: nothing taken yet)
            'money_at'  => $received > 0.009 ? ($moneyAt ?: $r['accountant_approved_at']) : null,
        ];
    }

    /** The two states in which a request's payment is still to be decided. */
    public const UNSETTLED = ['pending_accountant', 'returned_to_accountant'];

    /**
     * «پەسەندکردنی پارەدان» — the one way a request's payment is decided,
     * whoever does it: the accountant in the Approval Center
     * (api/finance-actions.php) or the X-ray department on its own pages
     * (api/xray-actions.php, by its switch in the settings).
     *
     * $in: decision approve_payment|approve_debt; new_amount (a corrected
     * price), discount_amount + discount_reason, received_amount, paid_at,
     * note — all optional. The row is locked first and everything is written
     * together or not at all, so two people pressing at the same moment can
     * never both book the money.
     *
     * @return array{success:bool,message?:string,stale?:bool}
     */
    public function settle($requestId, array $in, $userId, $role): array {
        $requestId = intval($requestId);
        $note = trim((string)($in['note'] ?? ''));
        $this->db->beginTransaction();
        try {
            $request = $requestId > 0
                ? $this->db->fetch("SELECT * FROM xray_requests WHERE id = :id FOR UPDATE", ['id' => $requestId])
                : null;
            if (!$request || !in_array($request['request_status'], self::UNSETTLED, true)) {
                $this->db->rollback();
                return ['success' => false, 'message' => 'پێشتر جێبەجێکراوە', 'stale' => true];
            }
            $decision = $in['decision'] ?? '';
            if (!in_array($decision, ['approve_payment', 'approve_debt'], true)) {
                throw new InvalidArgumentException('کردارێکی نادروست');
            }

            // Optional base-amount correction (it resets the discount to 0)
            $newAmountRaw = trim((string)($in['new_amount'] ?? ''));
            if ($newAmountRaw !== '') {
                $newAmount = filter_var($newAmountRaw, FILTER_VALIDATE_FLOAT);
                if ($newAmount === false || $newAmount < 0) {
                    throw new InvalidArgumentException('بڕی نادروست');
                }
                if (abs($newAmount - (float)$request['amount']) > 0.0001) {
                    $this->mustSucceed($this->correctAmount($requestId, $newAmount, $userId, $role, $note));
                }
            }

            $this->changeDiscount($requestId, $in, $userId);

            // بڕی وەرگیراوە — how much cash was actually taken. It, not the
            // نەقد/قەرز button, decides the settlement once it is sent:
            // full → نەقد, nothing → قەرز, anything between → part cash + the
            // rest as x-ray debt. The button is still honoured when the field
            // is absent (an older cached page) and whenever there is no money
            // on the request at all (a free/dont_cash x-ray, where "received
            // 0" means nothing was owed, not "make it debt").
            $current = $this->db->fetch("SELECT amount, final_amount FROM xray_requests WHERE id = :id", ['id' => $requestId]);
            $finalAmount = round((float)($current['final_amount'] ?: $current['amount']), 2);
            $receivedRaw = trim((string)($in['received_amount'] ?? ''));
            $received = null;
            if ($receivedRaw !== '' && $finalAmount > 0.009) {
                $received = filter_var($receivedRaw, FILTER_VALIDATE_FLOAT);
                if ($received === false || $received < 0) {
                    throw new InvalidArgumentException('بڕی وەرگیراوی نادروست');
                }
                $received = round((float)$received, 2);
                if ($received > $finalAmount + 0.009) {
                    throw new InvalidArgumentException('بڕی وەرگیراو لە کۆی کۆتایی زیاترە');
                }
            }

            // «ڕێکەوت و کاتی پارەدان»: the day the patient really paid, when
            // the approval comes later; empty = now.
            $paidAt = self::parseMoneyDate($in['paid_at'] ?? '');

            $debt = $this->db->tableExists('patient_xray_debts')
                ? $this->db->fetch("SELECT * FROM patient_xray_debts WHERE request_id = :id ORDER BY id LIMIT 1 FOR UPDATE", ['id' => $requestId])
                : null;
            if ($debt) {
                $result = $this->settleReturnedDebt($requestId, $debt, $finalAmount, $received, $decision, $userId, $role, $note, $paidAt);
            } elseif ($received === null) {
                $result = $decision === 'approve_payment'
                    ? $this->approvePaymentAndSendToXray($requestId, $userId, $role, $note, $paidAt)
                    : $this->approveDebtAndSendToXray($requestId, $userId, $role, $note);
            } elseif ($received >= $finalAmount - 0.009) {
                $result = $this->approvePaymentAndSendToXray($requestId, $userId, $role, $note, $paidAt);
            } elseif ($received <= 0.009) {
                $result = $this->approveDebtAndSendToXray($requestId, $userId, $role, $note);
            } else {
                $result = $this->approvePartialAndSendToXray($requestId, $received, $userId, $role, $note, $paidAt);
            }
            $this->mustSucceed($result);
            $this->db->commit();
            return ['success' => true];
        } catch (Throwable $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $this->safeMessage($e, 'settle')];
        }
    }

    /**
     * A request that was approved part cash (or as a debt with collections on
     * it), sent back, and is now approved again. Its debt row and the cash on
     * it are still there, so «وەرگیراو» is the total taken so far: only what
     * is new is booked, and nothing already collected is lost or counted twice.
     */
    private function settleReturnedDebt($requestId, array $debt, float $final, ?float $received, string $decision, $userId, $role, string $note, ?string $paidAt): array {
        $before = round((float)($this->db->fetch(
            "SELECT COALESCE(SUM(amount), 0) AS s FROM xray_debt_payments WHERE debt_id = :d", ['d' => (int)$debt['id']]
        )['s'] ?? 0), 2);
        if ($received === null) {
            $received = $decision === 'approve_payment' ? $final : $before;
        }
        if ($received < $before - 0.009) {
            throw new InvalidArgumentException('پێشتر ' . number_format($before) . ' لەم ئێکسڕەیە وەرگیراوە — بڕی وەرگیراو نابێت لەوە کەمتر بێت');
        }
        $now = date('Y-m-d H:i:s');
        if ($received - $before > 0.009) {
            $this->db->insert('xray_debt_payments', [
                'debt_id'        => (int)$debt['id'],
                'amount'         => round($received - $before, 2),
                'payment_method' => 'cash',
                'received_by'    => $userId,
                'notes'          => 'وەرگیراو لە کاتی پەسەندکردن' . ($note !== '' ? ' — ' . $note : ''),
                'created_at'     => $paidAt ?: $now,
            ]);
        }
        $remaining = round(max(0, $final - $received), 2);
        $this->db->update('patient_xray_debts', [
            'amount'           => $final,
            'remaining_amount' => $remaining,
            'status'           => $remaining <= 0.009 ? 'paid' : ($received > 0.009 ? 'partial' : 'pending'),
        ], 'id = :id', ['id' => (int)$debt['id']]);
        return $remaining <= 0.009
            ? $this->approvePaymentAndSendToXray($requestId, $userId, $role, $note, $paidAt)
            : $this->approveDebtAndSendToXray($requestId, $userId, $role, $note);
    }

    /** Cash collected so far on each request that has a debt row: [request_id => sum]. */
    public function collectedOnDebts(array $requestIds): array {
        $ids = array_values(array_filter(array_map('intval', $requestIds)));
        if (!$ids || !$this->db->tableExists('patient_xray_debts') || !$this->db->tableExists('xray_debt_payments')) {
            return [];
        }
        $rows = $this->db->fetchAll(
            "SELECT d.request_id, COALESCE(SUM(p.amount), 0) AS collected
             FROM patient_xray_debts d LEFT JOIN xray_debt_payments p ON p.debt_id = d.id
             WHERE d.request_id IN (" . implode(',', $ids) . ") GROUP BY d.request_id"
        );
        return array_map('floatval', array_column($rows, 'collected', 'request_id'));
    }

    /**
     * «داشکاندن» alone, on a request whose payment is not decided yet: the
     * X-ray department may write it even where only the accountant approves.
     */
    public function discountUnsettled($requestId, array $in, $userId): array {
        $requestId = intval($requestId);
        $this->db->beginTransaction();
        try {
            $request = $this->db->fetch("SELECT request_status FROM xray_requests WHERE id = :id FOR UPDATE", ['id' => $requestId]);
            if (!$request || !in_array($request['request_status'], self::UNSETTLED, true)) {
                $this->db->rollback();
                return ['success' => false, 'message' => 'پێشتر جێبەجێکراوە', 'stale' => true];
            }
            $this->changeDiscount($requestId, $in, $userId);
            $this->db->commit();
            return ['success' => true];
        } catch (Throwable $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $this->safeMessage($e, 'discountUnsettled')];
        }
    }

    /**
     * The form PREFILLS داشکاندن with the stored discount, so only a real
     * change writes, and typing 0 over an existing discount removes it. Read
     * after any price correction, which resets the discount to 0.
     */
    private function changeDiscount(int $requestId, array $in, $userId): void {
        $raw = trim((string)($in['discount_amount'] ?? ''));
        if ($raw === '') {
            return;
        }
        $discount = filter_var($raw, FILTER_VALIDATE_FLOAT);
        if ($discount === false || $discount < 0) {
            throw new InvalidArgumentException('داشکاندنی نادروست');
        }
        $stored = (float)($this->db->fetch(
            "SELECT discount_amount FROM xray_requests WHERE id = :id", ['id' => $requestId]
        )['discount_amount'] ?? 0);
        if (abs($discount - $stored) > 0.0001) {
            $this->mustSucceed($this->applyDiscount($requestId, $discount, trim((string)($in['discount_reason'] ?? '')), $userId));
        }
    }

    /**
     * «هەڵوەشاندنەوە»ی وەسڵ, by whoever may (Auth::canRemoveXray). The row is
     * never deleted: it becomes «هەڵوەشاوە» with the reason, and any money or
     * debt it had booked is taken back with its values kept in the audit log
     * (ApprovalReversal, the same as the Approval Center's سڕینەوە).
     */
    public function removeRequest($requestId, $userId, $role, $reason): array {
        require_once __DIR__ . '/AuditLog.php';
        require_once __DIR__ . '/ApprovalReversal.php';
        $requestId = intval($requestId);
        $reason = trim((string)$reason);
        if ($reason === '') {
            return ['success' => false, 'message' => 'هۆکاری هەڵوەشاندنەوە پێویستە'];
        }
        $this->db->beginTransaction();
        try {
            $r = $this->db->fetch("SELECT * FROM xray_requests WHERE id = :id FOR UPDATE", ['id' => $requestId]);
            if (!$r) {
                throw new RuntimeException('داواکاری نەدۆزرایەوە');
            }
            if ($r['request_status'] === 'cancelled') {
                $this->db->rollback();
                return ['success' => false, 'message' => 'پێشتر هەڵوەشێنراوەتەوە', 'stale' => true];
            }
            if (!empty($r['accountant_approved_at']) && $r['request_status'] !== 'pending_accountant') {
                $this->mustSucceed((new ApprovalReversal())->remove('xray', $requestId, (int)$userId, $reason));
            } else {
                // Never approved (still waiting, or free of charge): no money
                // was booked, so only its status changes.
                $this->mustSucceed($this->cancelWorkflowRequest($requestId, $userId, $role, $reason));
                AuditLog::log('xray_request_cancelled', 'xray_requests', $requestId, $r,
                    ['request_status' => 'cancelled', 'reason' => $reason], (int)$userId);
            }
            $this->db->commit();
            return ['success' => true];
        } catch (Throwable $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $this->safeMessage($e, 'removeRequest')];
        }
    }

    /** One step of a larger write failed → stop, so the whole of it is undone. */
    private function mustSucceed($result): void {
        if (empty($result['success'])) {
            throw new RuntimeException($result['message'] ?? 'کردارەکە جێبەجێ نەکرا');
        }
    }

    /** Our own messages are Kurdish and safe to show; a database error is logged instead. */
    private function safeMessage(Throwable $e, string $where): string {
        if (!($e instanceof PDOException) && ($e instanceof RuntimeException || $e instanceof InvalidArgumentException)
            && strpos($e->getMessage(), 'SQLSTATE') === false) {
            return $e->getMessage();
        }
        error_log("XrayManager::{$where} failed: " . $e->getMessage());
        return 'هەڵەیەک ڕوویدا، دووبارە هەوڵبدەرەوە';
    }

    public function sendAgainToXray($requestId, $userId, $role, $note = '') {
        $now = date('Y-m-d H:i:s');
        return $this->transitionWorkflow($requestId, 'pending_xray', null, 'sent_to_xray', $note, $userId, $role, [
            'accountant_id' => $userId,
            'accountant_approved_at' => $now,
            'xray_received_at' => $now
        ]);
    }

    public function markRefunded($requestId, $userId, $role, $note = '') {
        return $this->transitionWorkflow($requestId, 'returned_to_accountant', 'refunded', 'refunded', $note, $userId, $role, [
            'refunded_at' => date('Y-m-d H:i:s')
        ]);
    }

    public function correctAmount($requestId, $amount, $userId, $role, $note = '') {
        $amount = max(0, floatval($amount));
        try {
            $request = $this->db->fetch(
                "SELECT request_status, payment_status FROM xray_requests WHERE id = :id",
                ['id' => intval($requestId)]
            );
            if (!$request) {
                return ['success' => false, 'message' => 'X-Ray request not found'];
            }

            $this->db->update('xray_requests', [
                'amount' => $amount,
                'original_amount' => $amount,
                'discount_amount' => 0,
                'discount_reason' => null,
                'final_amount' => $amount,
                'last_updated_at' => date('Y-m-d H:i:s')
            ], 'id = :id', ['id' => intval($requestId)]);

            $this->logHistory(
                intval($requestId),
                $request['request_status'],
                $request['request_status'],
                $request['payment_status'],
                $request['payment_status'],
                'amount_corrected',
                "Amount corrected to {$amount}. " . $note,
                $userId,
                $role
            );

            return ['success' => true];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    public function cancelWorkflowRequest($requestId, $userId, $role, $reason = '') {
        return $this->transitionWorkflow($requestId, 'cancelled', null, 'cancelled', $reason, $userId, $role, [
            'cancel_reason' => $reason,
            'cancelled_at' => date('Y-m-d H:i:s')
        ]);
    }

    public function startXray($requestId, $userId, $role, $note = '') {
        return $this->transitionWorkflow($requestId, 'in_xray', null, 'xray_started', $note, $userId, $role, [
            'xray_started_at' => date('Y-m-d H:i:s')
        ]);
    }

    public function completeXray($requestId, $userId, $role, $notes = '') {
        $extra = [
            'completed_by' => $userId,
            'completed_at' => date('Y-m-d H:i:s'),
            'xray_completed_at' => date('Y-m-d H:i:s')
        ];

        if ($notes !== '') {
            $request = $this->getById($requestId);
            $existingNotes = $request['notes'] ?? '';
            $extra['notes'] = $existingNotes . ($existingNotes ? "\n---\n" : '') . "Completion notes: " . $notes;
        }

        return $this->transitionWorkflow($requestId, 'completed', null, 'xray_completed', $notes, $userId, $role, $extra);
    }

    public function returnToAccounting($requestId, $reason, $userId, $role) {
        // A free (dont_cash / not_required) request never had an accountant
        // stage, so it cannot be "returned" to one: the accountant would find a
        // 0-amount row with nothing to approve, and their only way out is
        // sendAgainToXray(), which leaves payment_status untouched — the exact
        // round trip that makes a free request look like it went through
        // accounting. Refused here, not just hidden in the UI, so no stale page
        // or direct POST can still do it.
        $current = $this->db->fetch(
            "SELECT payment_type, payment_status FROM xray_requests WHERE id = :id",
            ['id' => intval($requestId)]
        );
        if ($current
            && (($current['payment_type'] ?? '') === 'dont_cash'
                || ($current['payment_status'] ?? '') === 'not_required')) {
            return [
                'success' => false,
                'message' => 'ئەم داواکارییە بێ پارەدانە (پێویست ناکات) — ناتوانرێت بگەڕێندرێتەوە بۆ ژمێریار'
            ];
        }

        return $this->transitionWorkflow($requestId, 'returned_to_accountant', null, 'returned_to_accountant', $reason, $userId, $role, [
            'return_reason' => $reason,
            'returned_to_accountant_at' => date('Y-m-d H:i:s'),
            'returned_by_xray_user_id' => $userId
        ]);
    }

    /**
     * Get request by ID with full details
     *
     * requested_by_name is the DOCTOR the imaging belongs to, which is not
     * always the owner of `requested_by`: for a referral from an outside
     * doctor, requested_by is the staff member who typed the request and
     * external_doctor_id names the doctor, so the outside name has to win.
     * `filed_by_name` keeps the account that actually entered it.
     */
    public function getById($id) {
        $sql = "SELECT xr.*,
                p.full_name as patient_name, p.patient_code, p.phone as patient_phone,
                p.gender, p.date_of_birth, p.date_of_birth as patient_dob,
                COALESCE(xed.name, u1.full_name) as requested_by_name,
                xed.name as external_doctor_name,
                u1.full_name as filed_by_name,
                u2.full_name as completed_by_name,
                u3.full_name as accountant_approved_by_name,
                u4.full_name as returned_by_xray_name,
                c.case_number
                FROM xray_requests xr
                LEFT JOIN patients p ON xr.patient_id = p.id
                LEFT JOIN users u1 ON xr.requested_by = u1.id
                LEFT JOIN xray_external_doctors xed ON xed.id = xr.external_doctor_id
                LEFT JOIN users u2 ON xr.completed_by = u2.id
                LEFT JOIN users u3 ON xr.accountant_id = u3.id
                LEFT JOIN users u4 ON xr.returned_by_xray_user_id = u4.id
                LEFT JOIN cases c ON xr.case_id = c.id
                WHERE xr.id = :id";
        return $this->db->fetch($sql, ['id' => $id]);
    }

    /**
     * Get request by number
     */
    public function getByNumber($requestNumber) {
        $sql = "SELECT * FROM xray_requests WHERE request_number = :request_number";
        return $this->db->fetch($sql, ['request_number' => $requestNumber]);
    }

    /**
     * Get all requests with filters
     */
    public function getAll($page = 1, $limit = ITEMS_PER_PAGE, $filters = []) {
        $offset = ($page - 1) * $limit;
        $params = [];

        $sql = "SELECT xr.*,
                p.full_name as patient_name, p.patient_code,
                COALESCE(xed.name, u.full_name) as requested_by_name,
                xed.name as external_doctor_name
                FROM xray_requests xr
                LEFT JOIN patients p ON xr.patient_id = p.id
                LEFT JOIN users u ON xr.requested_by = u.id
                LEFT JOIN xray_external_doctors xed ON xed.id = xr.external_doctor_id
                WHERE 1=1";

        // Support both 'status' and 'request_status' filters for backward compatibility
        if (!empty($filters['status'])) {
            $sql .= " AND (xr.status = :status OR xr.request_status = :status)";
            $params['status'] = $filters['status'];
        }

        if (!empty($filters['request_status'])) {
            $sql .= " AND xr.request_status = :request_status";
            $params['request_status'] = $filters['request_status'];
        }

        if (!empty($filters['request_status_in']) && is_array($filters['request_status_in'])) {
            $placeholders = [];
            foreach (array_values($filters['request_status_in']) as $idx => $value) {
                $key = 'request_status_in_' . $idx;
                $placeholders[] = ':' . $key;
                $params[$key] = $value;
            }
            $sql .= " AND xr.request_status IN (" . implode(',', $placeholders) . ")";
        }

        if (!empty($filters['xray_type'])) {
            $sql .= " AND xr.xray_type = :xray_type";
            $params['xray_type'] = $filters['xray_type'];
        }

        if (!empty($filters['requested_by'])) {
            $sql .= " AND xr.requested_by = :requested_by";
            $params['requested_by'] = $filters['requested_by'];
        }

        if (!empty($filters['patient_id'])) {
            $sql .= " AND xr.patient_id = :patient_id";
            $params['patient_id'] = $filters['patient_id'];
        }

        if (!empty($filters['priority'])) {
            $sql .= " AND xr.priority = :priority";
            $params['priority'] = $filters['priority'];
        }

        if (!empty($filters['payment_status'])) {
            $sql .= " AND xr.payment_status = :payment_status";
            $params['payment_status'] = $filters['payment_status'];
        }

        if (!empty($filters['payment_type'])) {
            $sql .= " AND xr.payment_type = :payment_type";
            $params['payment_type'] = $filters['payment_type'];
        }

        if (!empty($filters['date_from'])) {
            $sql .= " AND DATE(xr.created_at) >= :date_from";
            $params['date_from'] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $sql .= " AND DATE(xr.created_at) <= :date_to";
            $params['date_to'] = $filters['date_to'];
        }

        if (!empty($filters['search'])) {
            $sql .= " AND (p.full_name LIKE :search OR xr.request_number LIKE :search2 OR CAST(xr.id AS CHAR) LIKE :search4 OR p.phone LIKE :search3)";
            $params['search'] = "%{$filters['search']}%";
            $params['search2'] = "%{$filters['search']}%";
            $params['search3'] = "%{$filters['search']}%";
            $params['search4'] = "%{$filters['search']}%";
        }

        // 'queue' = the x-ray room's turn order: urgent cases jump ahead,
        // everyone else strictly first-come-first-served. Default (history
        // and admin lists) stays newest-first.
        if (($filters['order'] ?? '') === 'queue') {
            $sql .= " ORDER BY (xr.priority = 'urgent') DESC, xr.created_at ASC LIMIT {$limit} OFFSET {$offset}";
        } else {
            $sql .= " ORDER BY xr.created_at DESC LIMIT {$limit} OFFSET {$offset}";
        }

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Get pending requests for X-Ray department
     */
    public function getPendingRequests() {
        return $this->getAll(1, 1000, ['status' => 'pending']);
    }

    /**
     * Get requests by doctor
     */
    public function getByDoctor($doctorId, $status = null, $page = 1, $limit = ITEMS_PER_PAGE) {
        $filters = ['requested_by' => $doctorId];
        if ($status) {
            $filters['status'] = $status;
        }
        return $this->getAll($page, $limit, $filters);
    }

    /**
     * Get requests by patient
     */
    public function getByPatient($patientId) {
        $sql = "SELECT xr.*,
                COALESCE(xed.name, u.full_name) as requested_by_name,
                xed.name as external_doctor_name
                FROM xray_requests xr
                LEFT JOIN users u ON xr.requested_by = u.id
                LEFT JOIN xray_external_doctors xed ON xed.id = xr.external_doctor_id
                WHERE xr.patient_id = :patient_id
                ORDER BY xr.created_at DESC";
        return $this->db->fetchAll($sql, ['patient_id' => $patientId]);
    }

    /**
     * A patient's X-rays as ONE doctor may see them: only the requests that
     * doctor ordered. X-ray images are diagnostic work data, so they follow the
     * same owner-only rule as cases — a doctor browsing the clinic directory
     * must never see a colleague's imaging. Admin/staff keep getByPatient().
     */
    public function getByPatientForDoctor($patientId, $doctorId) {
        $sql = "SELECT xr.*,
                COALESCE(xed.name, u.full_name) as requested_by_name,
                xed.name as external_doctor_name
                FROM xray_requests xr
                LEFT JOIN users u ON xr.requested_by = u.id
                LEFT JOIN xray_external_doctors xed ON xed.id = xr.external_doctor_id
                WHERE xr.patient_id = :patient_id AND xr.requested_by = :doctor_id
                ORDER BY xr.created_at DESC";
        return $this->db->fetchAll($sql, ['patient_id' => $patientId, 'doctor_id' => $doctorId]);
    }

    /** X-ray debt from this doctor's own requests only (see getByPatientForDoctor). */
    public function getPatientXrayDebtForDoctor($patientId, $doctorId) {
        if ($this->db->tableExists('patient_xray_debts')) {
            $sql = "SELECT COALESCE(SUM(" . self::remainingAmountSql('xr', 'pxd') . "), 0) as total_debt
                    FROM xray_requests xr
                    " . self::remainingAmountJoinSql('xr', 'pxd') . "
                    WHERE xr.patient_id = :patient_id
                    AND xr.requested_by = :doctor_id
                    AND " . self::debtWhereSql('xr');
        } else {
            $sql = "SELECT COALESCE(SUM(xr.final_amount), 0) as total_debt
                    FROM xray_requests xr
                    WHERE xr.patient_id = :patient_id
                    AND xr.requested_by = :doctor_id
                    AND " . self::debtWhereSql('xr');
        }
        $result = $this->db->fetch($sql, ['patient_id' => $patientId, 'doctor_id' => $doctorId]);
        return floatval($result['total_debt'] ?? 0);
    }

    /** What came in for a patient's X-rays: the paid ones, and the collected part of a debt. */
    private function xrayPaidSql(): string {
        $debts = $this->db->tableExists('patient_xray_debts');
        return "SELECT COALESCE(SUM(CASE WHEN xr.payment_status = 'paid' THEN xr.final_amount
                    ELSE " . ($debts ? 'GREATEST(0, xr.final_amount - ' . self::remainingAmountSql('xr', 'pxd') . ')' : '0') . " END), 0) as total_paid
                FROM xray_requests xr " . ($debts ? self::remainingAmountJoinSql('xr', 'pxd') : '') . "
                WHERE xr.patient_id = :patient_id AND xr.status <> 'cancelled'
                  AND xr.payment_status IN ('paid'," . self::debtStatusSqlList() . ')';
    }

    /** X-ray payments from this doctor's own requests only. */
    public function getPatientXrayPaidForDoctor($patientId, $doctorId) {
        $sql = $this->xrayPaidSql() . ' AND xr.requested_by = :doctor_id';
        $result = $this->db->fetch($sql, ['patient_id' => $patientId, 'doctor_id' => $doctorId]);
        return floatval($result['total_paid'] ?? 0);
    }

    /**
     * Get patient's total X-ray debt (unpaid X-rays)
     * This is separate from case/folder debts
     */
    public function getPatientXrayDebt($patientId) {
        if ($this->db->tableExists('patient_xray_debts')) {
            $sql = "SELECT COALESCE(SUM(" . self::remainingAmountSql('xr', 'pxd') . "), 0) as total_debt
                    FROM xray_requests xr
                    " . self::remainingAmountJoinSql('xr', 'pxd') . "
                    WHERE xr.patient_id = :patient_id
                    AND " . self::debtWhereSql('xr');
        } else {
            $sql = "SELECT COALESCE(SUM(xr.final_amount), 0) as total_debt
                    FROM xray_requests xr
                    WHERE xr.patient_id = :patient_id
                    AND " . self::debtWhereSql('xr');
        }
        $result = $this->db->fetch($sql, ['patient_id' => $patientId]);
        return floatval($result['total_debt'] ?? 0);
    }

    /**
     * Get patient's total paid X-rays
     */
    public function getPatientXrayPaid($patientId) {
        $result = $this->db->fetch($this->xrayPaidSql(), ['patient_id' => $patientId]);
        return floatval($result['total_paid'] ?? 0);
    }

    /**
     * Count requests
     */
    public function count($filters = []) {
        $params = [];
        $sql = "SELECT COUNT(*) as count FROM xray_requests xr
                LEFT JOIN patients p ON xr.patient_id = p.id
                WHERE 1=1";

        // Support both 'status' and 'request_status' filters for backward compatibility
        if (!empty($filters['status'])) {
            $sql .= " AND (xr.status = :status OR xr.request_status = :status)";
            $params['status'] = $filters['status'];
        }

        if (!empty($filters['request_status'])) {
            $sql .= " AND xr.request_status = :request_status";
            $params['request_status'] = $filters['request_status'];
        }

        if (!empty($filters['request_status_in']) && is_array($filters['request_status_in'])) {
            $placeholders = [];
            foreach (array_values($filters['request_status_in']) as $idx => $value) {
                $key = 'request_status_in_' . $idx;
                $placeholders[] = ':' . $key;
                $params[$key] = $value;
            }
            $sql .= " AND xr.request_status IN (" . implode(',', $placeholders) . ")";
        }

        if (!empty($filters['priority'])) {
            $sql .= " AND xr.priority = :priority";
            $params['priority'] = $filters['priority'];
        }
        
        if (!empty($filters['payment_status'])) {
            $sql .= " AND xr.payment_status = :payment_status";
            $params['payment_status'] = $filters['payment_status'];
        }

        if (!empty($filters['payment_type'])) {
            $sql .= " AND xr.payment_type = :payment_type";
            $params['payment_type'] = $filters['payment_type'];
        }

        if (!empty($filters['requested_by'])) {
            $sql .= " AND xr.requested_by = :requested_by";
            $params['requested_by'] = $filters['requested_by'];
        }

        if (!empty($filters['xray_type'])) {
            $sql .= " AND xr.xray_type = :xray_type";
            $params['xray_type'] = $filters['xray_type'];
        }

        if (!empty($filters['date_from'])) {
            $sql .= " AND DATE(xr.created_at) >= :date_from";
            $params['date_from'] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $sql .= " AND DATE(xr.created_at) <= :date_to";
            $params['date_to'] = $filters['date_to'];
        }

        if (!empty($filters['search'])) {
            $sql .= " AND (p.full_name LIKE :search OR xr.request_number LIKE :search2 OR CAST(xr.id AS CHAR) LIKE :search3)";
            $params['search'] = "%{$filters['search']}%";
            $params['search2'] = "%{$filters['search']}%";
            $params['search3'] = "%{$filters['search']}%";
        }

        return $this->db->fetch($sql, $params)['count'];
    }

    /**
     * Upload X-Ray image
     * Uploads to S3 (iDrive e2) if configured, otherwise falls back to local storage
     */
    public function uploadImage($requestId, $file, $userId, $description = '') {
        // Validate file
        if (!isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['success' => false, 'message' => 'فایلێک هەڵنەبژێردراوە'];
        }

        if ($file['size'] > $this->maxFileSize) {
            return ['success' => false, 'message' => 'قەبارەی فایل زۆر گەورەیە (زۆرترین: 10MB)'];
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($extension, $this->allowedExtensions)) {
            return ['success' => false, 'message' => 'جۆری فایل ڕێگەپێدراو نییە'];
        }

        // Generate unique filename
        $filename = uniqid() . '_' . time() . '.' . $extension;

        // Upload to S3 or local storage
        if ($this->useS3) {
            // Upload to S3 (iDrive e2)
            $s3Folder = 'xray/' . date('Y/m'); // Organize by year/month
            $uploadResult = $this->s3Uploader->uploadFromPost($file, $s3Folder, $filename);

            if (!$uploadResult['success']) {
                return ['success' => false, 'message' => $uploadResult['message'] ?? 'هەڵە لە بارکردنی فایل بۆ S3'];
            }

            $imagePath = $uploadResult['url']; // Full S3 URL
            $s3Key = $uploadResult['key']; // S3 key for deletion
        } else {
            // Fallback to local storage
            $filepath = $this->uploadDir . $filename;
            if (!move_uploaded_file($file['tmp_name'], $filepath)) {
                return ['success' => false, 'message' => 'هەڵە لە بارکردنی فایل'];
            }
            $imagePath = 'uploads/xray/' . $filename;
            $s3Key = null;
        }

        // Insert into database
        $imageData = [
            'request_id' => $requestId,
            'image_path' => $imagePath,
            'image_type' => $extension,
            'original_filename' => $file['name'],
            'file_size' => $file['size'],
            'description' => $description,
            'uploaded_by' => $userId,
            's3_key' => $s3Key // Store S3 key for deletion
        ];

        try {
            $imageId = $this->db->insert('xray_images', $imageData);
            return [
                'success' => true,
                'image_id' => $imageId,
                'filename' => $filename,
                'url' => $imagePath,
                's3_key' => $s3Key
            ];
        } catch (Exception $e) {
            // Delete uploaded file if database insert fails
            if ($this->useS3 && $s3Key) {
                $this->s3Uploader->deleteFile($s3Key);
            } elseif (!$this->useS3 && isset($filepath) && file_exists($filepath)) {
                unlink($filepath);
            }
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get images for a request
     */
    public function getImages($requestId) {
        $sql = "SELECT xi.*, u.full_name as uploaded_by_name
                FROM xray_images xi
                LEFT JOIN users u ON xi.uploaded_by = u.id
                WHERE xi.request_id = :request_id
                ORDER BY xi.created_at DESC";
        return $this->db->fetchAll($sql, ['request_id' => $requestId]);
    }

    /**
     * Delete image
     * Deletes from S3 or local storage based on where it was stored
     */
    public function deleteImage($imageId, $expectedRequestId = null) {
        // Scope by request so one request cannot delete another request's image
        $sql = "SELECT image_path, s3_key, request_id FROM xray_images WHERE id = :id";
        $image = $this->db->fetch($sql, ['id' => $imageId]);

        if ($image && $expectedRequestId !== null && (int)$image['request_id'] !== (int)$expectedRequestId) {
            return ['success' => false, 'message' => 'Not allowed'];
        }

        if ($image) {
            // Check if it's an S3 file
            if (!empty($image['s3_key']) && $this->useS3) {
                // Delete from S3
                $this->s3Uploader->deleteFile($image['s3_key']);
            } elseif (strpos($image['image_path'], 'http') !== 0) {
                // Delete local file (only if it's a relative path, not a URL)
                $filepath = APP_ROOT . '/' . $image['image_path'];
                if (file_exists($filepath)) {
                    unlink($filepath);
                }
            }

            // Delete database record
            $this->db->delete('xray_images', 'id = :id', ['id' => $imageId]);
            return ['success' => true];
        }

        return ['success' => false, 'message' => 'وێنە نەدۆزرایەوە'];
    }

    /**
     * Cancel request
     */
    public function cancelRequest($id) {
        return $this->updateStatus($id, 'cancelled');
    }

    /**
     * Complete request
     */
    public function completeRequest($id, $userId, $notes = '') {
        $data = [
            'status' => 'completed',
            'completed_by' => $userId,
            'completed_at' => date('Y-m-d H:i:s')
        ];

        if (!empty($notes)) {
            $request = $this->getById($id);
            $existingNotes = $request['notes'] ?? '';
            $data['notes'] = $existingNotes . ($existingNotes ? "\n---\n" : '') . "تێبینی تەواوبوون: " . $notes;
        }

        $result = $this->updateRequest($id, $data);

        if ($result['success']) {
            // Notify requesting doctor
            $this->notifyDoctor($id);
        }

        return $result;
    }

    /**
     * Get statistics
     */
    public function getStatistics($doctorId = null, $dateFrom = null, $dateTo = null) {
        $stats = [];
        $params = [];
        $where = "1=1";

        if ($doctorId) {
            $where .= " AND requested_by = :doctor_id";
            $params['doctor_id'] = $doctorId;
        }

        if ($dateFrom) {
            $where .= " AND DATE(created_at) >= :date_from";
            $params['date_from'] = $dateFrom;
        }

        if ($dateTo) {
            $where .= " AND DATE(created_at) <= :date_to";
            $params['date_to'] = $dateTo;
        }

        // Count by status (checking both status and request_status for backward compatibility)
        $sql = "SELECT 
                    COALESCE(NULLIF(request_status, ''), status) as status_key,
                    COUNT(*) as count 
                FROM xray_requests 
                WHERE {$where} 
                GROUP BY status_key";
        $byStatus = $this->db->fetchAll($sql, $params);
        $stats['by_status'] = [];
        foreach ($byStatus as $status) {
            $stats['by_status'][$status['status_key']] = $status['count'];
        }

        // Count by type
        $sql = "SELECT xray_type, COUNT(*) as count FROM xray_requests WHERE {$where} GROUP BY xray_type";
        $byType = $this->db->fetchAll($sql, $params);
        $stats['by_type'] = [];
        foreach ($byType as $type) {
            $stats['by_type'][$type['xray_type']] = $type['count'];
        }

        // Total
        $sql = "SELECT COUNT(*) as total FROM xray_requests WHERE {$where}";
        $stats['total'] = $this->db->fetch($sql, $params)['total'];

        // Today's count
        $todayParams = $params;
        $todayWhere = $where . " AND DATE(created_at) = CURDATE()";
        $sql = "SELECT COUNT(*) as today FROM xray_requests WHERE {$todayWhere}";
        $stats['today'] = $this->db->fetch($sql, $todayParams)['today'];

        // Pending count (checking pending_xray status for new workflow)
        $sql = "SELECT COUNT(*) as pending FROM xray_requests WHERE (request_status = 'pending_xray' OR status = 'pending')";
        if ($doctorId) {
            $sql .= " AND requested_by = :doctor_id";
            $stats['pending'] = $this->db->fetch($sql, ['doctor_id' => $doctorId])['pending'];
        } else {
            $stats['pending'] = $this->db->fetch($sql)['pending'];
        }

        // Total amount (for statistics)
        $sql = "SELECT COALESCE(SUM(amount), 0) as total_amount FROM xray_requests WHERE {$where}";
        $stats['total_amount'] = $this->db->fetch($sql, $params)['total_amount'];

        return $stats;
    }

    /**
     * Notify X-Ray department (or accounting) about a new request.
     * Task 8: delegates to Notification::notifyXrayWorkflow — kept as a
     * private method with this name/signature so transitionWorkflow's
     * callers don't change.
     */
    private function notifyXrayDepartment($requestId) {
        $request = $this->getById($requestId);
        if (!$request) {
            return;
        }

        $stage = (($request['request_status'] ?? '') === 'pending_xray') ? 'to_xray' : 'to_accountant';

        try {
            (new Notification())->notifyXrayWorkflow($requestId, $stage, [
                'request_number' => $request['request_number'],
                'patient_name' => $request['patient_name'],
            ]);
        } catch (Exception $e) {
            // Silently fail for notifications
        }
    }

    /**
     * Notify doctor about completed request.
     * Task 8: delegates to Notification::notifyXrayWorkflow.
     */
    private function notifyDoctor($requestId) {
        $request = $this->getById($requestId);

        if ($request) {
            try {
                (new Notification())->notifyXrayWorkflow($requestId, 'to_doctor', [
                    'request_number' => $request['request_number'],
                    'doctor_user_id' => $request['requested_by'],
                ]);
            } catch (Exception $e) {
                // Silently fail for notifications
            }
        }
    }

    /**
     * Notify X-Ray department to start scanning after accountant processes payment
     * Workflow: Doctor → Accountant (payment) → X-Ray Dept (scan)
     * Task 8: delegates to Notification::notifyXrayWorkflow.
     */
    private function notifyXrayDepartmentToScan($requestId) {
        $request = $this->getById($requestId);
        if (!$request) {
            return;
        }

        try {
            (new Notification())->notifyXrayWorkflow($requestId, 'to_scan', [
                'request_number' => $request['request_number'],
                'patient_name' => $request['patient_name'],
            ]);
        } catch (Exception $e) {
            // Silently fail for notifications
        }
    }

    /**
     * Get recent requests for dashboard
     */
    public function getRecent($limit = 5) {
        $sql = "SELECT xr.*,
                p.full_name as patient_name,
                COALESCE(xed.name, u.full_name) as requested_by_name,
                xed.name as external_doctor_name
                FROM xray_requests xr
                LEFT JOIN patients p ON xr.patient_id = p.id
                LEFT JOIN users u ON xr.requested_by = u.id
                LEFT JOIN xray_external_doctors xed ON xed.id = xr.external_doctor_id
                ORDER BY xr.created_at DESC
                LIMIT {$limit}";
        return $this->db->fetchAll($sql);
    }

    // ==========================================
    // Payment Workflow Methods
    // ==========================================

    /**
     * Complete X-ray scan (imaging done by X-ray department)
     * Workflow: Payment is already handled by Accountant before scan starts
     * X-ray dept only marks the imaging as completed here
     */
    public function completeAndAwaitPayment($id, $userId, $notes = '') {
        try {
            $this->db->beginTransaction();

            $request = $this->getById($id);
            if (!$request) {
                throw new Exception('داواکاری نەدۆزرایەوە');
            }

            // Only update imaging status to completed - payment already handled by accountant
            $data = [
                'status' => 'completed',
                'completed_by' => $userId,
                'completed_at' => date('Y-m-d H:i:s')
            ];

            if (!empty($notes)) {
                $existingNotes = $request['notes'] ?? '';
                $data['notes'] = $existingNotes . ($existingNotes ? "\n---\n" : '') . "تێبینی تەواوبوون: " . $notes;
            }

            $this->db->update('xray_requests', $data, 'id = :id', ['id' => $id]);

            // Log the completion
            $this->logPaymentAction($id, 'completed', [
                'notes' => 'سکانی ئێکسڕەی تەواوبوو. ' . $notes
            ], $userId);

            // Notify doctor about completion
            $this->notifyCompletedRequest($id);

            $this->db->commit();
            return ['success' => true, 'message' => 'سکانی ئێکسڕەی تەواوبوو'];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Apply discount to request (Admin only)
     */
    public function applyDiscount($id, $discountAmount, $discountReason, $userId) {
        try {
            $this->db->beginTransaction();

            $request = $this->getById($id);
            if (!$request) {
                throw new Exception('داواکاری نەدۆزرایەوە');
            }

            $originalAmount = floatval($request['original_amount'] ?: $request['amount']);
            $discountAmount = floatval($discountAmount);

            if ($discountAmount > $originalAmount) {
                throw new Exception('داشکاندن نابێت لە نرخی سەرەتایی زیاتر بێت');
            }

            $finalAmount = $originalAmount - $discountAmount;

            $data = [
                'original_amount' => $originalAmount,
                'discount_amount' => $discountAmount,
                'discount_reason' => $discountReason,
                'final_amount' => $finalAmount,
                'last_updated_at' => date('Y-m-d H:i:s')
            ];

            $this->db->update('xray_requests', $data, 'id = :id', ['id' => $id]);

            // Log the discount
            $this->logPaymentAction($id, 'discount_applied', [
                'original_amount' => $originalAmount,
                'discount_amount' => $discountAmount,
                'final_amount' => $finalAmount,
                'notes' => $discountReason
            ], $userId);

            $this->logHistory(
                $id,
                $request['request_status'] ?? null,
                $request['request_status'] ?? null,
                $request['payment_status'] ?? null,
                $request['payment_status'] ?? null,
                'amount_corrected',
                'Discount applied: ' . $discountAmount . '. ' . $discountReason,
                $userId,
                $_SESSION['role'] ?? null
            );

            $this->db->commit();
            return ['success' => true, 'final_amount' => $finalAmount];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Process cash payment (Admin)
     * @deprecated — replaced by Approval Center transitionWorkflow path 2026-08-26
     */
    public function processCashPayment($id, $userId, $notes = '') {
        throw new RuntimeException('deprecated: settle via approval center');
        try {
            $this->db->beginTransaction();

            $request = $this->getById($id);
            if (!$request) {
                throw new Exception('داواکاری نەدۆزرایەوە');
            }

            $finalAmount = floatval($request['final_amount'] ?: $request['amount']);

            $data = [
                'payment_status' => 'paid',
                'payment_type' => 'cash',
                'paid_at' => date('Y-m-d H:i:s'),
                'paid_by' => $userId,
                'settled_by' => $userId,
                'settled_at' => date('Y-m-d H:i:s'),
                'original_amount' => $finalAmount,
                'final_amount' => $finalAmount
            ];

            $this->db->update('xray_requests', $data, 'id = :id', ['id' => $id]);

            // Log the payment
            $this->logPaymentAction($id, 'paid_cash', [
                'original_amount' => $request['original_amount'],
                'discount_amount' => $request['discount_amount'],
                'final_amount' => $finalAmount,
                'notes' => $notes
            ], $userId);

            // Notify X-Ray department to start the scan
            $this->notifyXrayDepartmentToScan($id);

            $this->db->commit();
            return ['success' => true, 'amount_paid' => $finalAmount];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Process debt payment (record as debt on patient)
     * @deprecated — replaced by Approval Center transitionWorkflow path 2026-08-26
     */
    public function processDebtPayment($id, $userId, $dueDate = null, $notes = '') {
        throw new RuntimeException('deprecated: settle via approval center');
        try {
            $this->db->beginTransaction();

            $request = $this->getById($id);
            if (!$request) {
                throw new Exception('داواکاری نەدۆزرایەوە');
            }

            $finalAmount = floatval($request['final_amount'] ?: $request['amount']);

            // Update request status
            $data = [
                'payment_status' => 'debt',
                'payment_type' => 'non_cash',
                'settled_by' => $userId,
                'settled_at' => date('Y-m-d H:i:s'),
                'original_amount' => $finalAmount,
                'final_amount' => $finalAmount
            ];

            $this->db->update('xray_requests', $data, 'id = :id', ['id' => $id]);

            // Create debt record
            $debtData = [
                'patient_id' => $request['patient_id'],
                'request_id' => $id,
                'amount' => $finalAmount,
                'remaining_amount' => $finalAmount,
                'status' => 'pending',
                'due_date' => $dueDate,
                'notes' => $notes
            ];

            $debtId = $this->db->insert('patient_xray_debts', $debtData);

            // Log the debt
            $this->logPaymentAction($id, 'paid_debt', [
                'original_amount' => $request['original_amount'],
                'discount_amount' => $request['discount_amount'],
                'final_amount' => $finalAmount,
                'notes' => "قەرز تۆمارکرا - " . $notes
            ], $userId);

            // Notify X-Ray department to start the scan
            $this->notifyXrayDepartmentToScan($id);

            $this->db->commit();
            return ['success' => true, 'debt_id' => $debtId, 'amount' => $finalAmount];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Mark an X-ray request's debt as fully settled (payment_status → 'paid').
     * Called by DebtPayment::applyXrayPayment once a patient_xray_debts row
     * for the request reaches zero remaining. Does not touch request_status —
     * the X-ray workflow status is independent of debt collection.
     */
    public function markDebtSettled($requestId, $userId) {
        try {
            $this->db->beginTransaction();

            $request = $this->getById($requestId);
            if (!$request) {
                throw new Exception('داواکاری نەدۆزرایەوە');
            }

            $this->db->update('xray_requests', [
                'payment_status' => 'paid',
                'paid_at' => date('Y-m-d H:i:s'),
                'paid_by' => $userId
            ], 'id = :id', ['id' => $requestId]);

            $this->logPaymentAction($requestId, 'debt_paid', [
                'final_amount' => $request['final_amount'],
                'notes' => 'قەرز تەواو دراوە'
            ], $userId);

            $this->logHistory(
                $requestId,
                $request['request_status'] ?? null,
                $request['request_status'] ?? null,
                $request['payment_status'] ?? null,
                'paid',
                'debt_settled',
                'قەرزی ئێکسڕەی تەواو دراوە',
                $userId,
                $_SESSION['role'] ?? null
            );

            $this->db->commit();
            return ['success' => true];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get requests awaiting payment (for accountant/admin)
     * Workflow: Doctor creates → Accountant handles payment → X-ray dept scans
     * Shows pending requests where payment has not been processed yet
     */
    public function getAwaitingPayment($page = 1, $limit = ITEMS_PER_PAGE) {
        $offset = ($page - 1) * $limit;

        $sql = "SELECT xr.*,
                p.full_name as patient_name, p.patient_code, p.phone as patient_phone,
                COALESCE(xed.name, u.full_name) as requested_by_name,
                xed.name as external_doctor_name,
                u2.full_name as completed_by_name
                FROM xray_requests xr
                LEFT JOIN patients p ON xr.patient_id = p.id
                LEFT JOIN users u ON xr.requested_by = u.id
                LEFT JOIN xray_external_doctors xed ON xed.id = xr.external_doctor_id
                LEFT JOIN users u2 ON xr.completed_by = u2.id
                WHERE xr.payment_status IN ('pending', 'awaiting_payment')
                AND xr.status != 'cancelled'
                ORDER BY xr.created_at DESC
                LIMIT {$limit} OFFSET {$offset}";

        return $this->db->fetchAll($sql);
    }

    /**
     * Count awaiting payment requests
     * Requests where accountant hasn't processed payment yet
     */
    public function countAwaitingPayment() {
        $sql = "SELECT COUNT(*) as count FROM xray_requests
                WHERE payment_status IN ('pending', 'awaiting_payment') AND status != 'cancelled'";
        return $this->db->fetch($sql)['count'];
    }

    /**
     * Get patient debts
     */
    public function getPatientDebts($patientId = null, $status = null) {
        $params = [];
        $sql = "SELECT pxd.*,
                xr.request_number, xr.xray_type,
                p.full_name as patient_name, p.phone as patient_phone
                FROM patient_xray_debts pxd
                LEFT JOIN xray_requests xr ON pxd.request_id = xr.id
                LEFT JOIN patients p ON pxd.patient_id = p.id
                WHERE 1=1";

        if ($patientId) {
            $sql .= " AND pxd.patient_id = :patient_id";
            $params['patient_id'] = $patientId;
        }

        if ($status) {
            $sql .= " AND pxd.status = :status";
            $params['status'] = $status;
        }

        $sql .= " ORDER BY pxd.created_at DESC";

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * Pay debt (partial or full)
     */
    public function payDebt($debtId, $amount, $userId, $paymentMethod = 'cash', $notes = '') {
        try {
            $this->db->beginTransaction();

            $sql = "SELECT * FROM patient_xray_debts WHERE id = :id FOR UPDATE";
            $debt = $this->db->fetch($sql, ['id' => $debtId]);

            if (!$debt) {
                throw new Exception('قەرز نەدۆزرایەوە');
            }

            $amount = floatval($amount);
            $remaining = floatval($debt['remaining_amount']);

            if (!is_finite($amount) || $amount <= 0 || !in_array($paymentMethod, ['cash','card','transfer'], true)) {
                throw new InvalidArgumentException('بڕ یان شێوازی پارەدان نادروستە');
            }

            if ($amount > $remaining) {
                throw new Exception('بڕی پارە لە قەرزی ماوە زیاترە');
            }

            $newRemaining = $remaining - $amount;
            $newStatus = $newRemaining <= 0 ? 'paid' : 'partial';

            // Update debt
            $this->db->update('patient_xray_debts', [
                'remaining_amount' => $newRemaining,
                'status' => $newStatus
            ], 'id = :id', ['id' => $debtId]);

            // Record payment
            $this->db->insert('xray_debt_payments', [
                'debt_id' => $debtId,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'received_by' => $userId,
                'notes' => $notes
            ]);

            // If fully paid, update request status
            if ($newStatus === 'paid') {
                $this->db->update('xray_requests', [
                    'payment_status' => 'paid',
                    'paid_at' => date('Y-m-d H:i:s'),
                    'paid_by' => $userId
                ], 'id = :id', ['id' => $debt['request_id']]);

                $this->logPaymentAction($debt['request_id'], 'debt_paid', [
                    'final_amount' => $debt['amount'],
                    'notes' => 'قەرز تەواو دراوە'
                ], $userId);
            }

            CashboxLedger::capture('xray', (int)$debt['request_id'], (int)$userId, 'وەرگرتنی نەقدی قەرزی ئێکسڕەی');
            $this->db->commit();
            return ['success' => true, 'remaining' => $newRemaining, 'status' => $newStatus];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Log payment action for auditing
     */
    private function logPaymentAction($requestId, $action, $data, $userId) {
        $logData = [
            'request_id' => $requestId,
            'action' => $action,
            'original_amount' => $data['original_amount'] ?? null,
            'discount_amount' => $data['discount_amount'] ?? null,
            'final_amount' => $data['final_amount'] ?? null,
            'notes' => $data['notes'] ?? null,
            'performed_by' => $this->resolvePaymentLogUserId($userId)
        ];

        $this->db->insert('xray_payment_logs', $logData);
    }

    /**
     * Create a payment log entry from external callers using the same user resolution logic.
     */
    public function createPaymentLog(array $logData) {
        if (isset($logData['performed_by'])) {
            $logData['performed_by'] = $this->resolvePaymentLogUserId($logData['performed_by']);
        }

        return $this->db->insert('xray_payment_logs', $logData);
    }

    /**
     * Resolve the audit user id against the actual foreign-key target in this database.
     */
    private function resolvePaymentLogUserId($userId) {
        $userId = intval($userId);
        if ($userId <= 0) {
            return $userId;
        }

        $referenceTable = $this->getPaymentLogUserTable();
        if (!$referenceTable || !$this->db->tableExists($referenceTable)) {
            return $userId;
        }

        $existingId = $this->findMatchingUserIdInTable($referenceTable, ['id' => $userId]);
        if ($existingId !== null) {
            return $existingId;
        }

        $sourceUser = $this->db->fetch(
            "SELECT id, username, full_name FROM users WHERE id = :id",
            ['id' => $userId]
        );

        if ($sourceUser) {
            foreach (['username', 'full_name'] as $column) {
                if (!empty($sourceUser[$column])) {
                    $matchedId = $this->findMatchingUserIdInTable($referenceTable, [
                        $column => $sourceUser[$column]
                    ]);

                    if ($matchedId !== null) {
                        return $matchedId;
                    }
                }
            }
        }

        return $this->getFallbackPaymentLogUserId($referenceTable, $userId);
    }

    /**
     * Detect the referenced table for xray_payment_logs.performed_by at runtime.
     */
    private function getPaymentLogUserTable() {
        if ($this->paymentLogUserTable !== null) {
            return $this->paymentLogUserTable;
        }

        $sql = "SELECT REFERENCED_TABLE_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'xray_payment_logs'
                  AND COLUMN_NAME = 'performed_by'
                  AND REFERENCED_TABLE_NAME IS NOT NULL
                LIMIT 1";

        $row = $this->db->fetch($sql);
        $this->paymentLogUserTable = $row['REFERENCED_TABLE_NAME'] ?? 'users';

        return $this->paymentLogUserTable;
    }

    /**
     * Cache column metadata for compatibility lookups.
     */
    private function getTableColumns($tableName) {
        if (isset($this->paymentLogUserTableColumns[$tableName])) {
            return $this->paymentLogUserTableColumns[$tableName];
        }

        $rows = $this->db->fetchAll(
            "SELECT COLUMN_NAME
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table",
            ['table' => $tableName]
        );

        $columns = [];
        foreach ($rows as $row) {
            $columns[$row['COLUMN_NAME']] = true;
        }

        $this->paymentLogUserTableColumns[$tableName] = $columns;
        return $columns;
    }

    /**
     * Find a compatible user id in the target audit table.
     */
    private function findMatchingUserIdInTable($tableName, array $criteria) {
        $columns = $this->getTableColumns($tableName);
        $whereParts = [];
        $params = [];

        foreach ($criteria as $column => $value) {
            if (!isset($columns[$column]) || $value === null || $value === '') {
                continue;
            }

            $whereParts[] = "{$column} = :{$column}";
            $params[$column] = $value;
        }

        if (!$whereParts) {
            return null;
        }

        $sql = "SELECT id FROM {$tableName} WHERE " . implode(' AND ', $whereParts) . " LIMIT 1";
        $row = $this->db->fetch($sql, $params);

        return $row ? intval($row['id']) : null;
    }

    /**
     * Final fallback for legacy production schemas with a separate audit-user table.
     */
    private function getFallbackPaymentLogUserId($tableName, $originalUserId) {
        foreach ([['username' => 'admin'], ['role' => 'admin']] as $candidate) {
            $matchedId = $this->findMatchingUserIdInTable($tableName, $candidate);
            if ($matchedId !== null) {
                return $matchedId;
            }
        }

        $row = $this->db->fetch("SELECT id FROM {$tableName} ORDER BY id ASC LIMIT 1");
        return $row ? intval($row['id']) : $originalUserId;
    }

    /**
     * Notify admin and doctor about completed X-ray request
     */
    private function notifyCompletedRequest($requestId) {
        $request = $this->getById($requestId);

        if (!$request) return;

        // Notify the requesting doctor
        $this->db->insert('notifications', [
            'user_id' => $request['requested_by'],
            'type' => 'xray',
            'title' => 'ئێکسڕەی تەواوبوو',
            'message' => "ئێکسڕەی {$request['request_number']} بۆ {$request['patient_name']} تەواوبوو و ئامادەیە بۆ پارەدان",
            'link' => APP_URL . '/xray/view.php?id=' . $requestId
        ]);

        // Notify all accountants and admins
        $sql = "SELECT id FROM users WHERE role IN ('accountant', 'admin') AND is_active = 1";
        $financeUsers = $this->db->fetchAll($sql);

        foreach ($financeUsers as $financeUser) {
            $this->db->insert('notifications', [
                'user_id' => $financeUser['id'],
                'type' => 'xray',
                'title' => 'ئێکسڕەی ئامادەی پارەدان',
                'message' => "ئێکسڕەی {$request['request_number']} ئامادەیە بۆ وەرگرتنی پارە",
                'link' => APP_URL . '/xray/view.php?id=' . $requestId
            ]);
        }
    }

    /**
     * Get payment logs for a request
     */
    public function getPaymentLogs($requestId) {
        $logs = $this->db->fetchAll(
            "SELECT * FROM xray_payment_logs WHERE request_id = :request_id ORDER BY created_at ASC",
            ['request_id' => $requestId]
        );

        if (!$logs) {
            return [];
        }

        $referenceTable = $this->getPaymentLogUserTable();
        if (!$referenceTable || !$this->db->tableExists($referenceTable)) {
            return $logs;
        }

        $columns = $this->getTableColumns($referenceTable);
        if (!isset($columns['full_name'])) {
            return $logs;
        }

        $userIds = array_values(array_unique(array_filter(array_map(function($log) {
            return intval($log['performed_by'] ?? 0);
        }, $logs))));

        if (!$userIds) {
            return $logs;
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $nameRows = $this->db->fetchAll(
            "SELECT id, full_name FROM {$referenceTable} WHERE id IN ({$placeholders})",
            $userIds
        );

        $nameMap = [];
        foreach ($nameRows as $row) {
            $nameMap[intval($row['id'])] = $row['full_name'];
        }

        foreach ($logs as &$log) {
            $performedBy = intval($log['performed_by'] ?? 0);
            $log['performed_by_name'] = $nameMap[$performedBy] ?? '';
        }
        unset($log);

        return $logs;
    }

    /**
     * Get daily revenue report
     */
    public function getDailyReport($date = null) {
        $date = $date ?: date('Y-m-d');

        $sql = "SELECT
                COUNT(*) as total_completed,
                SUM(CASE WHEN payment_status = 'paid' THEN 1 ELSE 0 END) as paid_count,
                SUM(CASE WHEN payment_status IN ('debt', 'debt_pending', 'debt_approved') THEN 1 ELSE 0 END) as debt_count,
                SUM(CASE WHEN payment_status = 'paid' THEN original_amount ELSE 0 END) as total_original,
                SUM(CASE WHEN payment_status = 'paid' THEN discount_amount ELSE 0 END) as total_discount,
                SUM(CASE WHEN payment_status = 'paid' THEN final_amount ELSE 0 END) as total_revenue,
                SUM(CASE WHEN payment_status IN ('debt', 'debt_pending', 'debt_approved') THEN final_amount ELSE 0 END) as total_debt
                FROM xray_requests
                WHERE DATE(settled_at) = :date AND payment_status IN ('paid', 'debt', 'debt_pending', 'debt_approved')";

        return $this->db->fetch($sql, ['date' => $date]);
    }

    /**
     * Set price for request (Accountant/Admin - when doctor left price as 0)
     */
    public function setPrice($id, $amount, $userId) {
        try {
            $this->db->beginTransaction();

            $request = $this->getById($id);
            if (!$request) {
                throw new Exception('داواکاری نەدۆزرایەوە');
            }

            $amount = floatval($amount);
            if ($amount <= 0) {
                throw new Exception('نرخ دەبێت لە سفر زیاتر بێت');
            }

            $data = [
                'amount' => $amount,
                'original_amount' => $amount,
                'final_amount' => $amount
            ];

            $this->db->update('xray_requests', $data, 'id = :id', ['id' => $id]);

            // Log the action
            $this->logPaymentAction($id, 'price_set', [
                'original_amount' => $amount,
                'final_amount' => $amount,
                'notes' => 'نرخ لەلایەن ژمێریارەوە دانرا'
            ], $userId);

            $this->db->commit();
            return ['success' => true, 'amount' => $amount];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get payment statistics
     */
    public function getPaymentStatistics($dateFrom = null, $dateTo = null) {
        $params = [];
        $where = "1=1";

        if ($dateFrom) {
            $where .= " AND DATE(settled_at) >= :date_from";
            $params['date_from'] = $dateFrom;
        }

        if ($dateTo) {
            $where .= " AND DATE(settled_at) <= :date_to";
            $params['date_to'] = $dateTo;
        }

        $sql = "SELECT
                COUNT(*) as total_settled,
                SUM(original_amount) as total_original,
                SUM(discount_amount) as total_discount,
                SUM(final_amount) as total_final,
                SUM(CASE WHEN payment_status = 'paid' THEN final_amount ELSE 0 END) as cash_revenue,
                SUM(CASE WHEN payment_status IN ('debt', 'debt_pending', 'debt_approved') THEN final_amount ELSE 0 END) as debt_amount
                FROM xray_requests
                WHERE {$where} AND payment_status IN ('paid', 'debt', 'debt_pending', 'debt_approved')";

        return $this->db->fetch($sql, $params);
    }

    /**
     * Log X-Ray action to history tracking table
     */
    public function logHistory($requestId, $oldStatus, $newStatus, $oldPayStatus, $newPayStatus, $actionType, $actionNote, $userId, $role) {
        try {
            $this->db->insert('xray_request_history', [
                'request_id' => $requestId,
                'old_status' => $oldStatus,
                'new_status' => $newStatus,
                'old_payment_status' => $oldPayStatus,
                'new_payment_status' => $newPayStatus,
                'action_type' => $actionType,
                'action_note' => $actionNote,
                'changed_by_user_id' => $userId,
                'changed_by_role' => $role
            ]);
        } catch (Exception $e) {
            // Gracefully fail if migration hasn't been executed yet
        }
    }
}
