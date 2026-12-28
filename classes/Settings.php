<?php
/**
 * Settings - typed reader/writer for the `settings` key/value table
 * ڕێکخستنەکانی سیستەم
 *
 * The table is a flat key/value store (setting_key, setting_value,
 * setting_type, description). Pages used to query it ad-hoc; this class gives
 * one cached entry point so a setting can be read cheaply from anywhere,
 * including hot paths like the doctor↔patient access checks that run on every
 * patient page load.
 *
 * All values are cached per-request after the first read; set()/invalidate()
 * keep the cache honest. A missing `settings` table (fresh install, restore in
 * progress) degrades to the caller's default instead of throwing.
 */

require_once __DIR__ . '/Database.php';

class Settings
{
    /** Doctors may open/create cases for patients not assigned to them. */
    const ALLOW_UNASSIGNED_PATIENT_CASES = 'allow_unassigned_patient_cases';

    /**
     * Admins may still edit a visit invoice AFTER it was sent to the accountant.
     * OFF by default: a sent receipt is a document the accountant is working
     * from, so its treatments and its discount are frozen for everyone.
     */
    const ALLOW_EDIT_SENT_INVOICE = 'allow_edit_sent_invoice';

    /**
     * Accountant/admin may correct an APPROVED invoice in place — discount,
     * received figure, cash/debt/instalment, promise, accounting note — after
     * pressing «تەعدیل» on it in the Approval Center (it always opens locked),
     * while it STAYS approved with its original approval date (CaseInvoice::
     * editApproved), or cancel it outright with its money reversed
     * (classes/ApprovalReversal.php). OFF by default: an approved receipt is a
     * booked document, and changing one changes reported figures.
     */
    const ALLOW_EDIT_APPROVED_INVOICE = 'allow_edit_approved_invoice';

    /**
     * «وەرگیراو» on a receipt: ON (default) — only the accountant and the admin
     * write the money received; a doctor sees the figure but cannot type it, on
     * the receipt or in the send dialog. OFF — a doctor may declare it again on
     * their own draft, as before.
     */
    const DOCTOR_RECEIVED_LOCKED = 'doctor_received_locked';

    /**
     * دراوی پێشوو on a SENT or an APPROVED receipt of a historical case: OFF
     * (default) — it is typed only while the receipt is a draft. ON — the doctor
     * (and the admin) may still correct it after sending and after approval
     * (CaseInvoice::setPriorPaid). It is money from before the system, so no
     * cash report reads it; only the debt changes.
     */
    const PRIOR_PAID_ON_LOCKED_INVOICES = 'prior_paid_on_locked_invoices';

    /**
     * قەرزی پێشوو on a visit receipt: ON (default) — under the receipt's own
     * figures the sheet prints what the patient still owes from earlier
     * receipts (PatientFinance::previousDebt) and the grand total owed, so one
     * paper carries the whole account. OFF — the receipt shows only itself.
     */
    const RECEIPT_SHOWS_PREVIOUS_DEBT = 'receipt_shows_previous_debt';

    /**
     * Waiting room «بانگکردن»: OFF (default) — every doctor may call their own
     * patients in. ON — only the doctors listed in WAITING_CALL_DOCTOR_IDS may;
     * for the rest reception/admin calls the patient.
     */
    const WAITING_CALL_RESTRICTED = 'waiting_call_restricted';

    /** Comma-separated users.id of the doctors allowed to call while restricted. */
    const WAITING_CALL_DOCTOR_IDS = 'waiting_call_doctor_ids';

    /**
     * The X-ray section's own switches («ڕێکخستنەکان ← ئێکسڕەی»). A clinic
     * without the rows keeps the older rules; database/migrations/
     * 2026_12_31_xray_staff_options.sql turns the four on.
     *
     * DISCOUNT_STAFF_ONLY: داشکاندن on an X-ray is given by the X-ray
     *   department, the accountant and the admin only; a doctor's request goes
     *   out at the price list's figure.
     * STAFF_SETTLE: the X-ray department may approve the payment of a request
     *   itself (نەقد، بەشێک نەقد، قەرز), beside the accountant.
     * STAFF_REMOVE: the X-ray department may cancel any request, an approved
     *   one included: its money is reversed and the row stays as «هەڵوەشاوە».
     * CBCT_AREAS: a CBCT is asked for by the machine's five areas, not by
     *   tooth numbers (classes/CbctAreas.php).
     */
    const XRAY_DISCOUNT_STAFF_ONLY = 'xray_discount_staff_only';
    const XRAY_STAFF_SETTLE = 'xray_staff_settle';
    const XRAY_STAFF_REMOVE = 'xray_staff_remove';
    const XRAY_CBCT_AREAS = 'xray_cbct_areas';
    const XRAY_SWITCHES = [
        self::XRAY_DISCOUNT_STAFF_ONLY, self::XRAY_STAFF_SETTLE,
        self::XRAY_STAFF_REMOVE, self::XRAY_CBCT_AREAS,
    ];

    /**
     * How the five CBCT areas behave — chosen by the X-ray department itself
     * on xray/cbct-options.php. The first value of each is what a clinic has
     * until somebody chooses.
     *
     * ORDER: which side is drawn on the left of the row, so the form, the
     *   request page and the printed sheet look like the machine's own screen.
     * JAW: whether سەرەوە / خوارەوە is asked beside the areas.
     * PRICE: the segment (and so the price) is picked by hand, or follows the
     *   number of areas (CbctAreas::segment).
     */
    const XRAY_CBCT_ORDER = 'xray_cbct_order';
    const XRAY_CBCT_JAW = 'xray_cbct_jaw';
    const XRAY_CBCT_PRICE = 'xray_cbct_price';
    const XRAY_CBCT_CHOICES = [
        self::XRAY_CBCT_ORDER => ['left', 'right'],
        self::XRAY_CBCT_JAW   => ['ask', 'none'],
        self::XRAY_CBCT_PRICE => ['segment', 'areas'],
    ];

    /** @var array<string,string>|null all rows, loaded once per request */
    private static $cache = null;

    /** Load the whole table once — it is tiny (dozens of rows). */
    private static function load(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            try {
                $rows = Database::getInstance()->fetchAll(
                    "SELECT setting_key, setting_value FROM settings"
                );
                foreach ($rows as $row) {
                    self::$cache[$row['setting_key']] = (string)$row['setting_value'];
                }
            } catch (Throwable $e) {
                // Table missing / DB restoring — callers fall back to defaults.
                // Caught as Throwable because this runs on every patient page:
                // a settings problem must never fatal the app.
                error_log('[Settings] load failed: ' . $e->getMessage());
            }
        }
        return self::$cache;
    }

    /** Drop the per-request cache (after a write from another code path). */
    public static function invalidate(): void
    {
        self::$cache = null;
    }

    /** Raw string value, or $default when the key is absent. */
    public static function get(string $key, ?string $default = null): ?string
    {
        $all = self::load();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /**
     * Boolean value. '1', 'true', 'yes', 'on' are true; everything else false.
     * $default applies only when the key does not exist at all.
     */
    public static function getBool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null || $value === '') {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $value = self::get($key);
        return $value === null || $value === '' ? $default : (int)$value;
    }

    /** Insert or update one setting; keeps the request cache in sync. */
    public static function set(string $key, string $value, string $type = 'text', ?string $description = null): void
    {
        $db = Database::getInstance();
        $existing = $db->fetch("SELECT id FROM settings WHERE setting_key = :k", ['k' => $key]);
        if ($existing) {
            $data = ['setting_value' => $value];
            if ($description !== null) {
                $data['description'] = $description;
            }
            $db->update('settings', $data, 'setting_key = :k', ['k' => $key]);
        } else {
            $db->insert('settings', [
                'setting_key'   => $key,
                'setting_value' => $value,
                'setting_type'  => $type,
                'description'   => $description,
            ]);
        }
        self::load();
        self::$cache[$key] = $value;
    }

    // ── Named policy accessors ────────────────────────────────────────

    /** One of XRAY_CBCT_CHOICES; anything unknown reads as its first value. */
    public static function cbctChoice(string $key): string
    {
        $allowed = self::XRAY_CBCT_CHOICES[$key];
        $value = self::get($key);
        return in_array($value, $allowed, true) ? $value : $allowed[0];
    }

    /**
     * Transition switch (default ON).
     *
     * ON  — a doctor may look up ANY patient in the clinic (demographics only)
     *       and start a case for a patient nobody has assigned to them. Needed
     *       while historical data is still being organised.
     * OFF — a doctor only reaches patients they own, that reception referred to
     *       them (appointment / waiting-room), or that they registered.
     *
     * It NEVER affects WORK access: another doctor's cases, treatments, X-rays
     * and finances stay invisible in both modes.
     */
    public static function allowUnassignedPatientCases(): bool
    {
        return self::getBool(self::ALLOW_UNASSIGNED_PATIENT_CASES, true);
    }

    /**
     * Whether a sent invoice can still be edited (admin only, and only while
     * this is ON). Default OFF — sending is meant to be final.
     */
    public static function allowEditSentInvoice(): bool
    {
        return self::getBool(self::ALLOW_EDIT_SENT_INVOICE, false);
    }

    /**
     * Whether an approved invoice can be corrected in place, or cancelled with
     * its money reversed, by the accountant or an admin
     * (CaseInvoice::editApproved / ApprovalReversal, surfaced in the Approval
     * Center's invoice window and its پەسەندکراو tab). Default OFF — approval
     * is meant to be final.
     *
     * An in-place edit never touches the approval itself: the invoice stays
     * approved, same approver, same approval date. The full case editor also
     * uses this setting for treatment corrections, with paid-balance and
     * active installment-plan checks before saving.
     */
    public static function allowEditApprovedInvoice(): bool
    {
        return self::getBool(self::ALLOW_EDIT_APPROVED_INVOICE, false);
    }

    /** Whether دراوی پێشوو may still change on a sent or an approved receipt. Default OFF. */
    public static function priorPaidOnLockedInvoices(): bool
    {
        return self::getBool(self::PRIOR_PAID_ON_LOCKED_INVOICES, false);
    }

    /** Whether a visit receipt also prints the patient's earlier debt and the grand total owed. Default ON. */
    public static function receiptShowsPreviousDebt(): bool
    {
        return self::getBool(self::RECEIPT_SHOWS_PREVIOUS_DEBT, true);
    }

    /** Whether a doctor is kept from writing «وەرگیراو» on a receipt. Default ON. */
    public static function doctorReceivedLocked(): bool
    {
        return self::getBool(self::DOCTOR_RECEIVED_LOCKED, true);
    }

    /** Whether only the chosen doctors may call patients in from the waiting room. */
    public static function waitingCallRestricted(): bool
    {
        return self::getBool(self::WAITING_CALL_RESTRICTED, false);
    }

    /** @return int[] doctors allowed to call while the restriction is ON */
    public static function waitingCallDoctorIds(): array
    {
        $ids = array_map('intval', explode(',', (string)self::get(self::WAITING_CALL_DOCTOR_IDS, '')));
        return array_values(array_unique(array_filter($ids, static fn($id) => $id > 0)));
    }

    /**
     * May this doctor call their own waiting patients in (waiting-room.php
     * `call`)? Always true while the restriction is OFF. Admin and reception
     * are never affected — callers only ask this for the doctor role.
     */
    public static function doctorMayCallPatients(int $doctorUserId): bool
    {
        return !self::waitingCallRestricted()
            || in_array($doctorUserId, self::waitingCallDoctorIds(), true);
    }
}
