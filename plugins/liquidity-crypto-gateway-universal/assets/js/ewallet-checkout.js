/**
 * LP E-Wallet Checkout JS
 * 3-Step checkout flow: Choose Method → Transfer → Confirm
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    const root = document.getElementById('lp-ewallet-checkout-root');
    if (!root) return;

    const vars      = window.LP_EWalletVars;
    if (!vars) { console.error('LP_EWalletVars missing'); return; }

    const S         = vars.strings;
    const orderId   = root.dataset.orderId;
    const orderTotal = root.dataset.orderTotal;
    const currency  = root.dataset.orderCurrency;

    let allMethods     = [];
    let selectedMethod = null;
    let screenshotB64  = '';
    let currentStep    = 1; // 1: choose, 2: details, 3: confirm

    /* ─── Render App Shell ──────────────────────────────────────── */
    function renderShell() {
        root.innerHTML = `
            <div class="lp-ewallet-wrapper">
                <!-- Progress Steps -->
                <div class="lp-steps-bar" id="lp-steps">
                    <div class="lp-step active" data-step="1">
                        <div class="lp-step-icon">1</div>
                        <div class="lp-step-label">${S.step1}</div>
                    </div>
                    <div class="lp-step" data-step="2">
                        <div class="lp-step-icon">2</div>
                        <div class="lp-step-label">${S.step2}</div>
                    </div>
                    <div class="lp-step" data-step="3">
                        <div class="lp-step-icon">3</div>
                        <div class="lp-step-label">${S.step3}</div>
                    </div>
                </div>

                <!-- Amount Banner -->
                <div class="lp-amount-banner">
                    <p>${S.total_label}</p>
                    <div class="lp-amount-value">${orderTotal} ${currency}</div>
                </div>

                <!-- Dynamic Content Area -->
                <div id="lp-content-area"></div>

                <!-- Alert -->
                <div class="lp-checkout-alert" id="lp-alert"></div>
            </div>
        `;
    }

    /* ─── Update Progress Steps ─────────────────────────────────── */
    function updateSteps(step) {
        currentStep = step;
        document.querySelectorAll('.lp-step').forEach(function (el) {
            const s = parseInt(el.dataset.step);
            el.classList.toggle('active', s === step);
            el.classList.toggle('done',   s < step);
        });
    }

    /* ─── Show Alert ────────────────────────────────────────────── */
    function showAlert(msg, type) {
        const el = document.getElementById('lp-alert');
        if (!el) return;
        el.className = 'lp-checkout-alert ' + (type || 'info');
        el.innerHTML = msg;
    }

    function hideAlert() {
        const el = document.getElementById('lp-alert');
        if (el) { el.className = 'lp-checkout-alert'; el.innerHTML = ''; }
    }

    /* ─── STEP 1: Choose Method ─────────────────────────────────── */
    function renderStep1() {
        updateSteps(1);
        const contentArea = document.getElementById('lp-content-area');

        let cardsHtml = allMethods.map(function (m) {
            const colorStyle = `--method-color: ${m.color};`;
            const imgHtml    = m.image_url
                ? `<img class="lp-method-img" src="${m.image_url}" alt="${escHtml(m.label)}" />`
                : `<div class="lp-method-img-placeholder" style="background:${m.color};">${m.label.charAt(0)}</div>`;

            const nameAr = m.label_ar
                ? `<p class="lp-method-name-ar">${escHtml(m.label_ar)}</p>` : '';

            return `
                <div class="lp-method-card" data-method-id="${m.id}" style="${colorStyle}">
                    <div class="lp-method-check">✓</div>
                    ${imgHtml}
                    <p class="lp-method-name">${escHtml(m.label)}</p>
                    ${nameAr}
                </div>
            `;
        }).join('');

        contentArea.innerHTML = `
            <div class="lp-section-card">
                <h3 class="lp-section-title">💳 ${S.select_method}</h3>
                <div class="lp-methods-grid" id="lp-methods-grid">
                    ${cardsHtml || `<p class="lp-checkout-alert error" style="display:block;">${S.no_methods}</p>`}
                </div>
            </div>
        `;

        // Bind click events to method cards
        document.querySelectorAll('.lp-method-card').forEach(function (card) {
            card.addEventListener('click', function () {
                const methodId = this.dataset.methodId;
                selectedMethod = allMethods.find(function (m) { return String(m.id) === String(methodId); });
                if (selectedMethod) renderStep2();
            });
        });
    }

    /* ─── STEP 2: Transfer Details ──────────────────────────────── */
    function renderStep2() {
        updateSteps(2);
        const contentArea = document.getElementById('lp-content-area');
        const m = selectedMethod;

        const imgHtml = m.image_url
            ? `<img class="lp-method-logo-big" src="${m.image_url}" alt="${escHtml(m.label)}" />`
            : `<div class="lp-method-logo-big-placeholder" style="background:${m.color};">${m.label.charAt(0)}</div>`;

        const extraInfoHtml = m.extra_info
            ? `<div class="lp-extra-info-box">ℹ️ ${escHtml(m.extra_info)}</div>` : '';

        contentArea.innerHTML = `
            <div class="lp-section-card">
                <h3 class="lp-section-title">📤 ${S.send_to}: ${escHtml(m.label)}</h3>
                <div class="lp-payment-detail-box">
                    ${imgHtml}
                    <p class="lp-detail-account-label">${S.send_to}</p>
                    <p class="lp-detail-account-number" id="lp-account-num">${escHtml(m.account_number)}</p>
                    ${m.account_name ? `<p class="lp-detail-account-name">${S.account_name}: ${escHtml(m.account_name)}</p>` : ''}
                    <button class="lp-copy-number-btn" id="lp-copy-btn">
                        📋 ${S.copy}
                    </button>
                    ${extraInfoHtml}
                </div>
            </div>

            <div style="display:flex;gap:12px;margin-top:20px;">
                <button class="lp-submit-btn" id="lp-back-btn" style="background:linear-gradient(135deg,#6b7280,#9ca3af);flex:0 0 auto;width:auto;padding:14px 24px;">
                    ← Back
                </button>
                <button class="lp-submit-btn" id="lp-to-step3-btn" style="flex:1;">
                    I've sent the payment →
                </button>
            </div>
        `;

        // Copy button
        document.getElementById('lp-copy-btn').addEventListener('click', function () {
            navigator.clipboard && navigator.clipboard.writeText(m.account_number).then(function () {
                const btn = document.getElementById('lp-copy-btn');
                if (btn) { btn.textContent = '✅ ' + S.copied; btn.classList.add('copied'); }
                setTimeout(function () {
                    const btn2 = document.getElementById('lp-copy-btn');
                    if (btn2) { btn2.textContent = '📋 ' + S.copy; btn2.classList.remove('copied'); }
                }, 2000);
            });
        });

        // Back button
        document.getElementById('lp-back-btn').addEventListener('click', renderStep1);

        // Next button
        document.getElementById('lp-to-step3-btn').addEventListener('click', renderStep3);
    }

    /* ─── STEP 3: Confirm / Submit ──────────────────────────────── */
    function renderStep3() {
        updateSteps(3);
        screenshotB64 = '';
        const contentArea = document.getElementById('lp-content-area');
        const m = selectedMethod;

        const refFieldHtml = m.require_ref ? `
            <div class="lp-form-group">
                <label for="lp-ref-input">${S.ref_label} <span>(Required)</span></label>
                <input type="text" id="lp-ref-input" placeholder="${S.ref_placeholder}" />
            </div>
        ` : `
            <div class="lp-form-group">
                <label for="lp-ref-input">${S.ref_label} <span>(Optional)</span></label>
                <input type="text" id="lp-ref-input" placeholder="${S.ref_placeholder}" />
            </div>
        `;

        const phoneFieldHtml = `
            <div class="lp-form-group">
                <label for="lp-phone-input">${S.phone_label} <span>(Optional)</span></label>
                <input type="tel" id="lp-phone-input" placeholder="${S.phone_placeholder}" />
            </div>
        `;

        const screenshotFieldHtml = `
            <div class="lp-form-group">
                <label>${S.screenshot_label} ${m.require_screenshot ? '<span>(Required)</span>' : '<span>(Optional)</span>'}</label>
                <div class="lp-screenshot-uploader" id="lp-screenshot-drop">
                    <input type="file" id="lp-screenshot-input" accept="image/*" />
                    <div class="lp-upload-icon">📷</div>
                    <p>Click to upload or drag & drop your payment screenshot</p>
                    <img class="lp-screenshot-preview" id="lp-screenshot-preview" src="" alt="" />
                </div>
            </div>
        `;

        contentArea.innerHTML = `
            <div class="lp-section-card">
                <h3 class="lp-section-title">✅ ${S.step3}</h3>

                <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:12px 16px;margin-bottom:20px;font-size:13px;color:#15803d;">
                    ✅ Sending to: <strong>${escHtml(m.label)}</strong> — <strong>${escHtml(m.account_number)}</strong>
                </div>

                ${refFieldHtml}
                ${phoneFieldHtml}
                ${screenshotFieldHtml}

                <div style="display:flex;gap:12px;margin-top:8px;">
                    <button class="lp-submit-btn" id="lp-back-btn2" style="background:linear-gradient(135deg,#6b7280,#9ca3af);flex:0 0 auto;width:auto;padding:14px 24px;">
                        ← Back
                    </button>
                    <button class="lp-submit-btn" id="lp-submit-payment" style="flex:1;">
                        ${S.submit_btn}
                    </button>
                </div>
            </div>
        `;

        // Real-time input cleaning
        const refInput = document.getElementById('lp-ref-input');
        if (refInput) {
            refInput.addEventListener('input', function () {
                this.value = this.value.replace(/\s+/g, ''); // strip all spaces
            });
        }

        const phoneInput = document.getElementById('lp-phone-input');
        if (phoneInput) {
            phoneInput.addEventListener('input', function () {
                this.value = this.value.replace(/\D/g, ''); // strip non-digits
            });
        }

        // Screenshot preview
        document.getElementById('lp-screenshot-input').addEventListener('change', function () {
            const file = this.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function (e) {
                screenshotB64 = e.target.result;
                const preview = document.getElementById('lp-screenshot-preview');
                if (preview) { preview.src = screenshotB64; preview.style.display = 'block'; }
            };
            reader.readAsDataURL(file);
        });

        // Back button
        document.getElementById('lp-back-btn2').addEventListener('click', renderStep2);

        // Submit button
        document.getElementById('lp-submit-payment').addEventListener('click', submitPayment);
    }

    /* ─── Submit Payment ────────────────────────────────────────── */
    function submitPayment() {
        const m            = selectedMethod;
        const refInput     = document.getElementById('lp-ref-input');
        const refNumber    = refInput ? refInput.value.trim() : '';
        const phoneInput   = document.getElementById('lp-phone-input');
        const senderPhone  = phoneInput ? phoneInput.value.trim() : '';
        const submitBtn    = document.getElementById('lp-submit-payment');

        // Validate required fields
        if (m.require_ref && !refNumber) {
            showAlert('⚠️ Please enter your transaction reference number.', 'error');
            return;
        }
        if (m.require_screenshot && !screenshotB64) {
            showAlert('⚠️ Please upload a screenshot of your payment.', 'error');
            return;
        }

        // Loading state
        submitBtn.disabled = true;
        submitBtn.innerHTML = `<span class="lp-spinner"></span> ${S.submitting}`;
        hideAlert();

        const payload = {
            order_id:          parseInt(orderId),
            method_id:         m.id,
            ref_number:        refNumber,
            sender_phone:      senderPhone,
            screenshot_base64: screenshotB64 || ''
        };

        fetch(vars.api_url + 'ewallet/submit', {
            method:  'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce':   vars.nonce
            },
            body: JSON.stringify(payload)
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data.success) {
                showAlert('✅ ' + (data.message || S.success_msg), 'success');
                setTimeout(function () {
                    window.location.href = data.redirect || '/';
                }, 2500);
            } else {
                submitBtn.disabled = false;
                submitBtn.innerHTML = S.submit_btn;
                showAlert('❌ ' + (data.message || S.error_msg), 'error');
            }
        })
        .catch(function () {
            submitBtn.disabled = false;
            submitBtn.innerHTML = S.submit_btn;
            showAlert('❌ ' + S.error_msg, 'error');
        });
    }

    /* ─── Helper: Escape HTML ───────────────────────────────────── */
    function escHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /* ─── INIT ──────────────────────────────────────────────────── */
    renderShell();
    showAlert('Loading payment methods...', 'info');

    fetch(vars.api_url + 'ewallet/methods?order_id=' + orderId, {
        method:  'GET',
        headers: { 'X-WP-Nonce': vars.nonce }
    })
    .then(function (r) { return r.json(); })
    .then(function (data) {
        hideAlert();
        if (!Array.isArray(data) || data.length === 0) {
            showAlert(S.no_methods, 'error');
            return;
        }
        allMethods = data;
        renderStep1();
    })
    .catch(function () {
        showAlert(S.error_msg, 'error');
    });
});
