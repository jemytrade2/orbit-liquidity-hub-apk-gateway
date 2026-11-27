# Orbit Liquidity Hub v2.0.0 & Universal Payment Gateway v6.5.0

Multi-site Egyptian E-Wallet (Vodafone Cash, InstaPay, Etisalat Cash, Orange Cash, WE Pay, Fawry) + Crypto USDT (`TRC20` / `BEP20`) payment verification hub.

## Components
1. **Android Application (`android/`) — `Orbit Liquidity Hub v2.0.0`**
   - Connects unlimited sites simultaneously (**MedCore SaaS**, **WooCommerce Stores**, and **Custom Webhooks**).
   - Dual listener engine: **SMS BroadcastReceiver (Dual-SIM aware)** + **NotificationListenerService** for InstaPay & wallet push notifications with 60s SHA-256 deduplication.
   - **Cross-Site Claim Lock** (`/lp-crypto/v1/ewallet/claim-lock`): prevents a single transfer from activating orders on two different sites.
   - **QR Code Pairing**, **SQLite Offline Retry Queue**, and **5-minute Live Heartbeat**.
2. **WordPress / WooCommerce Universal Plugin (`plugins/liquidity-crypto-gateway-universal/`) — `v6.5.0`**
   - Drop-in WooCommerce gateway + headless WordPress support with Pairing QR generator and Device Heartbeat monitor.

Built & maintained by [Orbit Software](https://orbitsoftware.xyz).
