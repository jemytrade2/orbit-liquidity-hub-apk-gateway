document.addEventListener('DOMContentLoaded', function () {
    const root = document.getElementById('lp-crypto-checkout-root');
    if (!root) return;

    // Load variables passed from PHP
    const vars = window.LPCryptoVars;
    if (!vars) {
        console.error('LPCryptoVars missing');
        return;
    }

    const orderId = root.getAttribute('data-order-id');

    // Available Networks (Filter empty wallets)
    const networks = [];
    if (vars.wallet_trc20) networks.push({ id: 'trc20', label: 'USDT (TRC20)', wallet: vars.wallet_trc20 });
    if (vars.wallet_bep20) networks.push({ id: 'bep20', label: 'USDT (BEP20)', wallet: vars.wallet_bep20 });
    if (vars.wallet_btc) networks.push({ id: 'btc', label: 'Bitcoin (BTC)', wallet: vars.wallet_btc });

    if (networks.length === 0) {
        root.innerHTML = '<div class="lp-alert error">No crypto wallets configured by the administrator.</div>';
        return;
    }

    let activeNetwork = networks[0];

    // Build the UI
    const buildUI = () => {
        // Apply dynamic colors to the wrapper
        const styleString = `
            --lp-bg: ${vars.color_bg};
            --lp-primary: ${vars.color_primary};
            --lp-secondary: ${vars.color_secondary};
        `;

        let tabsHtml = networks.map(n => `
            <button class="lp-tab-btn ${n.id === activeNetwork.id ? 'active' : ''}" data-network="${n.id}">
                ${n.label}
            </button>
        `).join('');

        let displayTotal = `<strong style="font-size:1.2em; color:var(--lp-primary);">${vars.order_total} ${vars.order_currency}</strong>`;
        let cryptoAmount = parseFloat(vars.order_total);
        let exchangeRate = parseFloat(vars.exchange_rate);
        
        if (exchangeRate && exchangeRate !== 1) {
            cryptoAmount = (vars.order_total / exchangeRate).toFixed(2);
            displayTotal += `<br><span style="font-size:0.9em; color:var(--lp-secondary);">(≈ ${cryptoAmount} USDT / USD)</span>`;
        } else {
            displayTotal += `<br><span style="font-size:0.9em; color:var(--lp-secondary);">(≈ ${cryptoAmount} USDT)</span>`;
        }

        root.innerHTML = `
            <div class="lp-crypto-wrapper" style="${styleString}">
                <div class="lp-crypto-header">
                    <h2>Complete Your Payment</h2>
                    <p>Please transfer exactly ${displayTotal} using your preferred network below.</p>
                </div>

                <div class="lp-network-tabs">
                    ${tabsHtml}
                </div>

                <div class="lp-payment-details">
                    <div class="lp-qr-placeholder" id="lp-qr-container">
                        <!-- We use an external high-res QR API for simplicity without requiring heavily loaded JS libs -->
                        <img src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=${encodeURIComponent(activeNetwork.wallet)}" alt="QR Code" />
                    </div>
                    
                    <div class="lp-wallet-box">
                        <span class="lp-wallet-label">Send to this ${activeNetwork.label} Wallet</span>
                        <p class="lp-wallet-address" id="lp-active-wallet">${activeNetwork.wallet}</p>
                        <button class="lp-copy-btn" id="lp-btn-copy">Copy Address</button>
                    </div>
                </div>

                <div class="lp-verify-section">
                    <label class="lp-verify-label">Already sent the payment? <span style="color:#e74c3c;font-size:0.85em;">(Required)</span></label>
                    <div class="lp-input-group">
                        <input type="text" id="lp-tx-hash" class="lp-tx-input" placeholder="Paste Transaction Hash (TXID) here..." autocomplete="off">
                        <button id="lp-btn-verify" class="lp-btn-verify">Verify Payment</button>
                    </div>
                    <div id="lp-status-message" class="lp-alert"></div>
                </div>
            </div>
        `;

        bindEvents();
    };

    const bindEvents = () => {
        // Tab Switching
        const tabs = root.querySelectorAll('.lp-tab-btn');
        tabs.forEach(tab => {
            tab.addEventListener('click', function () {
                const networkId = this.getAttribute('data-network');
                activeNetwork = networks.find(n => n.id === networkId);
                buildUI(); // Re-render with new active network
            });
        });

        // Copy Address
        const copyBtn = document.getElementById('lp-btn-copy');
        if (copyBtn) {
            copyBtn.addEventListener('click', function () {
                var textArea = document.createElement("textarea");
                textArea.value = activeNetwork.wallet;
                document.body.appendChild(textArea);
                textArea.select();
                try {
                    document.execCommand('copy');
                    copyBtn.innerText = 'Copied!';
                    setTimeout(() => copyBtn.innerText = 'Copy Address', 2000);
                } catch (err) { }
                document.body.removeChild(textArea);
            });
        }

        // Verify Payment
        const verifyBtn = document.getElementById('lp-btn-verify');
        const txInput = document.getElementById('lp-tx-hash');
        const statusBox = document.getElementById('lp-status-message');

        if (verifyBtn && txInput) {
            verifyBtn.addEventListener('click', function () {
                const txHash = txInput.value.trim();

                if (!txHash) {
                    statusBox.className = 'lp-alert error';
                    statusBox.innerText = 'Please enter a valid TX Hash.';
                    return;
                }

                // UI loading state
                verifyBtn.disabled = true;
                verifyBtn.innerHTML = '<span class="lp-spinner"></span> Verifying...';
                statusBox.className = 'lp-alert info';
                statusBox.innerText = 'Querying blockchain... this may take a few seconds.';

                // Constants for polling
                const maxAttempts = 15;
                const pollInterval = 60000; // 60 seconds
                let currentAttempt = 1;

                const checkPayment = () => {
                    // Prepare AJAX data
                    const postData = {
                        order_id: orderId,
                        tx_hash: txHash,
                        network: activeNetwork.id
                    };

                    fetch(vars.api_url + 'verify', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-WP-Nonce': vars.nonce
                        },
                        body: JSON.stringify(postData)
                    })
                        .then(response => response.json())
                        .then(data => {
                            if (data.success) {
                                verifyBtn.disabled = false;
                                verifyBtn.innerText = 'Verify Payment';
                                statusBox.className = 'lp-alert success';
                                statusBox.innerText = data.message || 'Payment verified! Redirecting...';

                                setTimeout(() => {
                                    window.location.href = data.redirect || '/';
                                }, 1500);
                            } else {
                                // If pending and we have attempts left, retry
                                const isPending = data.code === 'tx_pending' || data.code === 'tx_not_found';

                                if (isPending && currentAttempt < maxAttempts) {
                                    currentAttempt++;
                                    const secondsLeft = Math.ceil((pollInterval / 1000));
                                    statusBox.className = 'lp-alert info';
                                    statusBox.innerHTML = `Transaction pending/confirming. Checking again in <span id="lp-countdown">${secondsLeft}</span> seconds... (Attempt ${currentAttempt}/${maxAttempts})`;

                                    // Tick down UI
                                    let timeLeft = secondsLeft;
                                    const timerInterval = setInterval(() => {
                                        timeLeft--;
                                        const cdEl = document.getElementById('lp-countdown');
                                        if (cdEl) cdEl.innerText = timeLeft;
                                        if (timeLeft <= 0) {
                                            clearInterval(timerInterval);
                                        }
                                    }, 1000);

                                    setTimeout(() => {
                                        checkPayment();
                                    }, pollInterval);

                                } else {
                                    // Failed or max attempts reached
                                    verifyBtn.disabled = false;
                                    verifyBtn.innerText = 'Verify Payment';
                                    statusBox.className = 'lp-alert error';

                                    if (currentAttempt >= maxAttempts && isPending) {
                                        statusBox.innerText = 'Verification timeout (15 mins). Please check the hash or contact support.';
                                    } else {
                                        statusBox.innerText = data.message || 'Failed to verify transaction. Please check the hash and try again.';
                                    }
                                }
                            }
                        })
                        .catch(err => {
                            verifyBtn.disabled = false;
                            verifyBtn.innerText = 'Verify Payment';
                            statusBox.className = 'lp-alert error';
                            statusBox.innerText = 'Network error occurred parsing the blockchain. Please try again.';
                        });
                };

                // Start first check
                checkPayment();
            });
        }
    };

    // Initial render
    buildUI();
});
