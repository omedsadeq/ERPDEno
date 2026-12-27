<?php
/**
 * وەرگرتنی پارەی قەرز — the window that takes a payment on a patient's debt.
 * Shown by includes/debt_window.php; opened with openPaymentModal(id, name, debt, code).
 * After a payment, closing it calls debtWindowDone() (reload, unless the page has its own).
 */
?>
<!-- Payment Modal - Compact Modern Design -->
<style>
/* Compact Payment Dialog Styles */
.pay-overlay {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.5);
    z-index: 9999;
    align-items: center;
    justify-content: center;
    backdrop-filter: blur(2px);
}

.pay-overlay.show {
    display: flex;
}

.pay-dialog {
    max-width: 420px;
    width: 95%;
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
    background: #fff;
    animation: paySlideIn 0.25s ease-out;
}

@keyframes paySlideIn {
    from { opacity: 0; transform: translateY(-20px) scale(0.98); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}

.pay-header {
    background: linear-gradient(135deg, #2e7d32 0%, #1b5e20 100%);
    color: white;
    padding: 12px 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.pay-header h4 {
    margin: 0;
    color: #fff;
    font-size: 15px;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 8px;
}

.pay-close {
    background: rgba(255,255,255,0.15);
    border: none;
    color: white;
    width: 28px;
    height: 28px;
    border-radius: 6px;
    cursor: pointer;
    transition: all 0.2s;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 14px;
}

.pay-close:hover {
    background: rgba(255,255,255,0.25);
}

.pay-body {
    padding: 14px 16px;
}

/* Compact Patient + Debt Info Row */
.pay-info-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
    margin-bottom: 12px;
}

.pay-patient-card {
    background: linear-gradient(135deg, #f3e5f5 0%, #e1bee7 100%);
    border: 1px solid #ce93d8;
    border-radius: 8px;
    padding: 10px 12px;
    display: flex;
    align-items: center;
    gap: 10px;
}

.pay-patient-card .avatar {
    width: 36px;
    height: 36px;
    background: linear-gradient(135deg, #9c27b0 0%, #7b1fa2 100%);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 14px;
    font-weight: 700;
    flex-shrink: 0;
}

.pay-patient-card .info {
    min-width: 0;
}

.pay-patient-card .name {
    font-size: 13px;
    font-weight: 600;
    color: #4a148c;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.pay-patient-card .code {
    font-size: 10px;
    color: #7b1fa2;
    font-family: var(--app-font-family);
}

.pay-debt-card {
    background: linear-gradient(135deg, #ffebee 0%, #ffcdd2 100%);
    border: 1px solid #ef9a9a;
    border-radius: 8px;
    padding: 10px 12px;
    display: flex;
    align-items: center;
    gap: 10px;
}

.pay-debt-card .icon {
    width: 36px;
    height: 36px;
    background: linear-gradient(135deg, #f44336 0%, #d32f2f 100%);
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 16px;
    flex-shrink: 0;
}

.pay-debt-card .info .label {
    font-size: 10px;
    color: #c62828;
    font-weight: 500;
}

.pay-debt-card .info .value {
    font-size: 16px;
    font-weight: 700;
    color: #b71c1c;
    font-family: var(--app-font-family);
    direction: ltr;
    text-align: right;
}

/* Credit Balance (inline) */
.pay-credit-row {
    background: linear-gradient(135deg, #e8f5e9 0%, #c8e6c9 100%);
    border: 1px solid #a5d6a7;
    border-radius: 8px;
    padding: 8px 12px;
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
}

.pay-credit-row .icon {
    width: 28px;
    height: 28px;
    background: linear-gradient(135deg, #4caf50 0%, #388e3c 100%);
    border-radius: 6px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 12px;
}

.pay-credit-row .label {
    font-size: 11px;
    color: #2e7d32;
    font-weight: 500;
}

.pay-credit-row .value {
    font-size: 14px;
    font-weight: 700;
    color: #1b5e20;
    font-family: var(--app-font-family);
    direction: ltr;
    margin-right: auto;
}

/* Compact Form Grid */
.pay-form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
    margin-bottom: 10px;
}

.pay-form-grid.full {
    grid-template-columns: 1fr;
}

.pay-field {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.pay-field label {
    font-size: 11px;
    font-weight: 600;
    color: #37474f;
    display: flex;
    align-items: center;
    gap: 4px;
}

.pay-field label i {
    color: #2e7d32;
    font-size: 10px;
}

.pay-field label .req {
    color: #f44336;
}

.pay-field input,
.pay-field select,
.pay-field textarea {
    padding: 8px 10px;
    border: 1.5px solid #e0e0e0;
    border-radius: 6px;
    font-size: 13px;
    font-family: var(--app-font-family);
    transition: all 0.2s;
    background: #fff;
}

.pay-field input {
    direction: ltr;
    text-align: left;
}

.pay-field select {
    direction: rtl;
}

.pay-field textarea {
    direction: rtl;
    resize: none;
}

.pay-field input:focus,
.pay-field select:focus,
.pay-field textarea:focus {
    border-color: #2e7d32;
    box-shadow: 0 0 0 2px rgba(46, 125, 50, 0.1);
    outline: none;
}

/* Compact Quick Amount Buttons */
.pay-quick-btns {
    display: flex;
    gap: 6px;
    margin-top: 6px;
    flex-wrap: wrap;
}

.pay-quick-btn {
    padding: 5px 10px;
    border: 1px solid #e0e0e0;
    border-radius: 5px;
    background: #fff;
    font-size: 11px;
    font-family: var(--app-font-family);
    cursor: pointer;
    transition: all 0.2s;
    color: #546e7a;
}

.pay-quick-btn:hover {
    border-color: #2e7d32;
    background: #e8f5e9;
    color: #2e7d32;
}

.pay-quick-btn.full {
    background: linear-gradient(135deg, #2e7d32 0%, #1b5e20 100%);
    color: white;
    border-color: #2e7d32;
}

/* Compact Distribution Preview */
.pay-preview {
    margin: 10px 0;
    padding: 10px;
    background: #f8f9fa;
    border-radius: 8px;
    border: 1px solid #e0e0e0;
}

.pay-preview h5 {
    font-size: 11px;
    margin: 0 0 8px;
    color: #37474f;
    display: flex;
    align-items: center;
    gap: 5px;
    font-weight: 600;
}

.pay-preview h5 i {
    color: #2e7d32;
    font-size: 10px;
}

.pay-preview-items {
    max-height: 120px;
    overflow-y: auto;
}

.pay-preview-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px;
    margin-bottom: 4px;
    border-radius: 5px;
    font-size: 11px;
}

.pay-preview-summary {
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid #e0e0e0;
    font-size: 11px;
    font-family: var(--app-font-family);
}

.pay-preview-summary .row {
    display: flex;
    justify-content: space-between;
    margin-bottom: 3px;
}

.pay-preview-summary .highlight {
    padding: 5px 8px;
    border-radius: 4px;
    margin-top: 4px;
}

.pay-preview-summary .highlight.credit {
    background: #e3f2fd;
}

.pay-preview-summary .highlight.remaining {
    background: #fff3e0;
}

/* Compact Footer */
.pay-footer {
    padding: 10px 16px;
    background: #f8f9fa;
    border-top: 1px solid #e0e0e0;
    display: flex;
    gap: 8px;
    flex-direction: row-reverse;
}

.pay-btn {
    padding: 8px 16px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    display: flex;
    align-items: center;
    gap: 5px;
    transition: all 0.2s;
    border: none;
    font-family: inherit;
}

.pay-btn-primary {
    background: linear-gradient(135deg, #2e7d32 0%, #1b5e20 100%);
    color: white;
}

.pay-btn-primary:hover {
    background: linear-gradient(135deg, #1b5e20 0%, #0d3d12 100%);
}

.pay-btn-primary:disabled {
    background: #bdbdbd;
    cursor: not-allowed;
}

.pay-btn-secondary {
    background: white;
    color: #546e7a;
    border: 1px solid #e0e0e0;
}

.pay-btn-secondary:hover {
    background: #f5f5f5;
}

@media (max-width: 480px) {
    .pay-dialog {
        width: 98%;
        margin: 8px;
    }
    .pay-info-row {
        grid-template-columns: 1fr;
    }
    .pay-form-grid {
        grid-template-columns: 1fr;
    }
}
</style>

<div class="pay-overlay" id="paymentModal">
    <div class="pay-dialog">
        <div class="pay-header">
            <h4><i class="fas fa-money-bill-wave"></i> وەرگرتنی پارە</h4>
            <button type="button" class="pay-close" onclick="closePaymentModal()"><i class="fas fa-times"></i></button>
        </div>
        <form id="paymentForm" onsubmit="submitPayment(event)">
            <input type="hidden" id="modalPatientId" name="patient_id">
            <div class="pay-body">
                <!-- Patient + Debt Info Row -->
                <div class="pay-info-row">
                    <div class="pay-patient-card">
                        <div class="avatar" id="modalPatientInitial">-</div>
                        <div class="info">
                            <div class="name" id="modalPatientName">-</div>
                            <div class="code" id="modalPatientCode">-</div>
                        </div>
                    </div>
                    <div class="pay-debt-card">
                        <div class="icon"><i class="fas fa-hand-holding-usd"></i></div>
                        <div class="info">
                            <div class="label">کۆی قەرز</div>
                            <div class="value" id="modalDebtAmount">0</div>
                        </div>
                    </div>
                </div>

                <div id="payableNote" style="display:none;background:#fff8e1;border-radius:8px;padding:8px 12px;margin-bottom:10px;font-size:12px;line-height:1.8;color:#7a4b00;"></div>

                <!-- Credit Balance (if exists) -->
                <div class="pay-credit-row" id="creditRow" style="display: none;">
                    <div class="icon"><i class="fas fa-wallet"></i></div>
                    <span class="label">باڵانس:</span>
                    <span class="value" id="modalCreditAmount">0</span>
                </div>

                <!-- Amount + Method Row -->
                <div class="pay-form-grid">
                    <div class="pay-field">
                        <label><i class="fas fa-coins"></i> بڕی پارە <span class="req">*</span></label>
                        <input type="text" inputmode="numeric" pattern="[0-9,\.]*"
                               name="amount" id="paymentAmount" required placeholder="0"
                               oninput="previewPaymentDistribution()">
                        <div class="pay-quick-btns">
                            <button type="button" class="pay-quick-btn" onclick="setQuickAmount(50000)">50,000</button>
                            <button type="button" class="pay-quick-btn" onclick="setQuickAmount(100000)">100,000</button>
                            <button type="button" class="pay-quick-btn" onclick="setQuickAmount(200000)">200,000</button>
                            <button type="button" class="pay-quick-btn full" onclick="setFullAmount()">تەواو</button>
                        </div>
                    </div>
                    <div class="pay-field">
                        <label><i class="fas fa-credit-card"></i> شێواز <span class="req">*</span></label>
                        <select name="payment_method" required>
                            <option value="cash">نەقد</option>
                            <option value="card">کارتی بانکی</option>
                            <option value="transfer">گواستنەوە</option>
                            <option value="other">هی تر</option>
                        </select>
                    </div>
                </div>

                <!-- Distribution Preview -->
                <div class="pay-preview" id="distributionPreview" style="display: none;">
                    <h5><i class="fas fa-chart-pie"></i> پێشبینی دابەشکردن</h5>
                    <div class="pay-preview-items" id="distributionItems"></div>
                    <div class="pay-preview-summary" id="distributionSummary"></div>
                </div>

                <!-- Notes -->
                <div class="pay-form-grid full">
                    <div class="pay-field">
                        <label><i class="fas fa-comment"></i> تێبینی</label>
                        <textarea name="notes" rows="2" placeholder="تێبینی ئارەزوومەندانە..."></textarea>
                    </div>
                </div>
            </div>
            <div class="pay-footer">
                <button type="submit" class="pay-btn pay-btn-primary" id="submitPaymentBtn">
                    <i class="fas fa-check-circle"></i> وەرگرتن
                </button>
                <button type="button" class="pay-btn pay-btn-secondary" onclick="closePaymentModal()">
                    <i class="fas fa-times"></i> داخستن
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function escapeText(text) {
    const box = document.createElement('div');
    box.textContent = text ?? '';
    return box.innerHTML;
}

// Payment Modal Functions - Flexible Distribution System
let currentPatientData = {};
let debtItems = [];
let previewTimeout = null;
let paymentTaken = false;
// the window as it was, put back after «وەرگیرا» was shown in its place
const paymentWindowMarkup = document.querySelector('#paymentModal .pay-dialog').innerHTML;

function openPaymentModal(patientId, patientName, debtAmount, patientCode = '') {
    if (paymentTaken) {
        document.querySelector('#paymentModal .pay-dialog').innerHTML = paymentWindowMarkup;
        paymentTaken = false;
    }
    currentPatientData = {
        id: patientId,
        name: patientName,
        debt: debtAmount,
        payable: debtAmount, // what can be taken here; loadDebtItems() puts the exact figure
        code: patientCode
    };

    document.getElementById('modalPatientId').value = patientId;
    document.getElementById('modalPatientName').textContent = patientName;
    document.getElementById('modalPatientInitial').textContent = patientName.charAt(0);
    document.getElementById('modalPatientCode').textContent = patientCode || 'P-' + patientId;
    document.getElementById('modalDebtAmount').innerHTML = formatNumber(debtAmount) + ' <small>د</small>';
    document.getElementById('payableNote').style.display = 'none';
    document.getElementById('submitPaymentBtn').disabled = false;

    // Reset form
    document.getElementById('paymentForm').reset();
    document.getElementById('distributionPreview').style.display = 'none';
    document.getElementById('distributionItems').innerHTML = '';
    document.getElementById('distributionSummary').innerHTML = '';

    // Load debt items for this patient
    loadDebtItems(patientId);

    document.getElementById('paymentModal').classList.add('show');
    document.getElementById('paymentAmount').focus();
}

function loadDebtItems(patientId) {
    fetch(`<?= APP_URL ?>/api/debt_payment.php?action=get_debt_items&patient_id=${patientId}`)
        .then(response => response.json())
        .then(data => {
            if (data.success && currentPatientData.id === patientId) {
                debtItems = data.data.items || [];
                currentPatientData.credit = data.data.credit_balance || 0;
                currentPatientData.debt = Number(data.data.total_debt);
                currentPatientData.payable = Number(data.data.payable);
                document.getElementById('modalDebtAmount').innerHTML = formatNumber(currentPatientData.debt) + ' <small>د</small>';

                // Say it when a part of the debt cannot be taken in this window
                const opening = Number(data.data.opening_debt || 0);
                const waiting = debtItems.reduce((sum, item) => sum + Number(item.remaining) - Number(item.payable), 0);
                const notes = [];
                if (opening > 0) notes.push(`${formatNumber(opening)} قەرزی کۆنە (پێش سیستەم) و وەسڵی نییە، لە کەشفی حیسابی نەخۆش ڕاست دەکرێتەوە`);
                if (waiting > 0) notes.push(`${formatNumber(waiting)} چاوەڕوانی بڕیاری داشکاندنە`);
                const note = document.getElementById('payableNote');
                note.style.display = notes.length ? 'block' : 'none';
                note.textContent = !notes.length ? ''
                    : (currentPatientData.payable > 0.009 ? `لێرە تا ${formatNumber(currentPatientData.payable)} وەردەگیرێت: ` : 'لێرە پارەی بۆ وەرناگیرێت: ') + notes.join('، ') + '.';
                document.getElementById('submitPaymentBtn').disabled = currentPatientData.payable <= 0.009;

                // Show credit if exists
                const creditRow = document.getElementById('creditRow');
                if (currentPatientData.credit > 0) {
                    creditRow.style.display = 'flex';
                    document.getElementById('modalCreditAmount').textContent = formatNumber(currentPatientData.credit) + ' د';
                } else {
                    creditRow.style.display = 'none';
                }
            }
        })
        .catch(error => {
            console.error('Error loading debt items:', error);
        });
}

function closePaymentModal() {
    document.getElementById('paymentModal').classList.remove('show');
    if (paymentTaken) { // the numbers behind the window are old now
        debtWindowDone();
        return;
    }
    document.getElementById('paymentForm').reset();
    document.getElementById('distributionPreview').style.display = 'none';
    debtItems = [];
}

function setQuickAmount(amount) {
    document.getElementById('paymentAmount').value = amount;
    previewPaymentDistribution();
}

function setFullAmount() {
    document.getElementById('paymentAmount').value = currentPatientData.payable;
    previewPaymentDistribution();
}

// Force Latin (English) digits in number formatting
function formatNumber(num) {
    return new Intl.NumberFormat('en-US').format(Number(num || 0));
}

// Convert Arabic-Indic and Eastern Arabic digits to English digits
function toEnglishDigits(str) {
    return String(str)
        .replace(/[٠-٩]/g, d => "٠١٢٣٤٥٦٧٨٩".indexOf(d))
        .replace(/[۰-۹]/g, d => "۰۱۲۳۴۵۶۷۸۹".indexOf(d))
        .replace(/[^\d.,]/g, ''); // Remove any non-numeric characters except . and ,
}

function previewPaymentDistribution() {
    clearTimeout(previewTimeout);

    const inputEl = document.getElementById('paymentAmount');
    // Convert to English digits and clean
    inputEl.value = toEnglishDigits(inputEl.value);

    const amount = parseFloat(inputEl.value.replace(/,/g, '')) || 0;
    const previewDiv = document.getElementById('distributionPreview');
    const itemsDiv = document.getElementById('distributionItems');
    const summaryDiv = document.getElementById('distributionSummary');

    if (amount <= 0) {
        previewDiv.style.display = 'none';
        return;
    }

    // Debounce the API call
    previewTimeout = setTimeout(() => {
        fetch(`<?= APP_URL ?>/api/debt_payment.php?action=preview_payment&patient_id=${currentPatientData.id}&amount=${amount}`)
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    previewDiv.style.display = 'block';
                    renderDistributionPreview(data.data, itemsDiv, summaryDiv);
                }
            })
            .catch(error => {
                console.error('Error previewing distribution:', error);
            });
    }, 300);
}

function renderDistributionPreview(preview, itemsDiv, summaryDiv) {
    let itemsHtml = '';

    preview.allocations.forEach((alloc, index) => {
        const item = alloc.item;
        const statusIcon = alloc.status === 'fully_paid' ? 'check-circle' :
                          alloc.status === 'partial' ? 'adjust' : 'circle';
        const statusColor = alloc.status === 'fully_paid' ? '#4caf50' :
                           alloc.status === 'partial' ? '#ff9800' : '#9e9e9e';
        const bgColor = alloc.status === 'fully_paid' ? '#e8f5e9' :
                       alloc.status === 'partial' ? '#fff3e0' : '#fafafa';

        itemsHtml += `
            <div style="display: flex; align-items: center; gap: 10px; padding: 8px; margin-bottom: 6px; background: ${bgColor}; border-radius: 6px; font-size: 12px;">
                <i class="fas fa-${statusIcon}" style="color: ${statusColor}; font-size: 14px;"></i>
                <div style="flex: 1; min-width: 0;">
                    <div style="font-weight: 600; color: #2c3e50; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                        ${index + 1}. ${escapeText(item.item_name)}
                    </div>
                    <div style="color: #757575; font-size: 11px;">
                        ${item.item_type === 'case' ? 'کەیس' : 'ئێکسڕەی'} • قەرز: ${formatNumber(item.remaining)} د
                    </div>
                </div>
                <div style="text-align: left; flex-shrink: 0;">
                    <div style="font-weight: 700; color: ${statusColor};">
                        ${alloc.allocated > 0 ? formatNumber(alloc.allocated) + ' د' : '-'}
                    </div>
                    ${alloc.remaining_after > 0 ? `<div style="font-size: 10px; color: #f44336;">ماوە: ${formatNumber(alloc.remaining_after)}</div>` : ''}
                </div>
            </div>
        `;
    });

    itemsDiv.innerHTML = itemsHtml;

    // Summary
    let summaryHtml = `
        <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
            <span>کۆی قەرز:</span>
            <span style="font-weight: 600;">${formatNumber(preview.total_debt)} د</span>
        </div>
        <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
            <span>پارەی دراو:</span>
            <span style="font-weight: 600; color: #4caf50;">${formatNumber(preview.total_allocated)} د</span>
        </div>
    `;

    if (preview.credit > 0) {
        summaryHtml += `
            <div style="background: #ffebee; color: #c62828; padding: 6px 8px; border-radius: 4px; margin-top: 6px; line-height: 1.8;">
                <i class="fas fa-exclamation-triangle"></i>
                ${formatNumber(preview.credit)} لە قەرزەکە زیاترە. لێرە تەنها تا ${formatNumber(preview.payable)} وەردەگیرێت؛ زیادەکە بە «ئامانەت» وەربگرە.
            </div>
        `;
    }

    const remaining = preview.debt_after;
    if (remaining > 0) {
        summaryHtml += `
            <div style="display: flex; justify-content: space-between; background: #fff3e0; padding: 6px 8px; border-radius: 4px; margin-top: 6px;">
                <span><i class="fas fa-exclamation-circle" style="color: #ff9800;"></i> قەرزی ماوە:</span>
                <span style="font-weight: 700; color: #ff9800;">${formatNumber(remaining)} د</span>
            </div>
        `;
    }

    summaryDiv.innerHTML = summaryHtml;
}

function submitPayment(event) {
    event.preventDefault();

    const formData = new FormData(event.target);
    formData.append('action', 'make_payment');

    // Convert Arabic-Indic digits to English and clean
    const amountStr = toEnglishDigits(formData.get('amount')).replace(/,/g, '');
    formData.set('amount', amountStr);
    const amount = parseFloat(amountStr) || 0;

    if (amount <= 0) {
        showToast('error', 'تکایە بڕێکی دروست داخل بکە');
        return;
    }

    if (amount > currentPatientData.payable) {
        showToast('error', currentPatientData.payable > 0
            ? `لێرە تەنها تا ${formatNumber(currentPatientData.payable)} وەردەگیرێت. ئەگەر زیاتری دا، زیادەکە بە «ئامانەت» وەربگرە`
            : 'ئەم نەخۆشە هیچ قەرزێکی نییە کە لێرە وەربگیرێت');
        return;
    }

    // Disable submit button
    const submitBtn = document.getElementById('submitPaymentBtn');
    const originalText = submitBtn.innerHTML;
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> پرۆسێس دەکرێت...';

    // Send to new flexible payment API
    fetch('<?= APP_URL ?>/api/debt_payment.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            showPaymentDone(data);
        } else {
            showToast('error', data.message || 'پارەکە تۆمار نەکرا، تکایە دووبارە هەوڵ بدە');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    })
    .catch(error => {
        showToast('error', 'هەڵەیەک ڕوویدا لە پەیوەندیکردن بە سێرڤەر');
        console.error('Error:', error);
        submitBtn.disabled = false;
        submitBtn.innerHTML = originalText;
    });
}

// After the money is taken: what it was written on, and the receipt of each case.
function showPaymentDone(data) {
    const rows = (data.allocations || []).map(alloc => `
        <div style="display:flex;align-items:center;gap:10px;padding:8px 10px;margin-bottom:6px;background:#e8f5e9;border-radius:6px;font-size:13px;">
            <div style="flex:1;min-width:0;">
                <b>${escapeText(alloc.item_name)}</b>
                ${alloc.remaining_after > 0.009 ? `<div style="font-size:11px;color:#c62828;">ماوە: ${formatNumber(alloc.remaining_after)}</div>` : '<div style="font-size:11px;color:#2e7d32;">هەمووی درا</div>'}
            </div>
            <b style="color:#2e7d32;">${formatNumber(alloc.amount)}</b>
            ${alloc.payment_id ? `<a href="<?= APP_URL ?>/cases/voucher.php?payment=${Number(alloc.payment_id)}" target="_blank" class="pay-quick-btn" style="text-decoration:none;"><i class="fas fa-print"></i> قەبز</a>` : ''}
        </div>`).join('');
    document.querySelector('#paymentModal .pay-body').innerHTML = `
        <div style="text-align:center;margin-bottom:12px;">
            <i class="fas fa-check-circle" style="font-size:40px;color:#4caf50;"></i>
            <div style="font-size:16px;font-weight:700;margin-top:8px;">${formatNumber(data.total_paid)} دینار لە ${escapeText(currentPatientData.name)} وەرگیرا</div>
        </div>${rows}`;
    document.querySelector('#paymentModal .pay-footer').innerHTML =
        '<button type="button" class="pay-btn pay-btn-primary" onclick="closePaymentModal()"><i class="fas fa-check"></i> تەواو</button>';
    paymentTaken = true;
}

// Close modal on outside click
document.getElementById('paymentModal').addEventListener('click', function(e) {
    if (e.target === this) {
        closePaymentModal();
    }
});
</script>
