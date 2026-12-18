# Changelog

## 1.0.1 - 2026-12-18
- The Reasons column on the Fraud Hold Review page now escapes each reason line on its own and puts a line break between lines. The page looks the same as before. This removes the unescaped output that the Magento coding standard check reported.

## 1.0.0 - 2026-12-24
- First release.
- Queue each new order (storefront, REST, GraphQL, PayPal Express, multishipping; admin orders optional) in `mconnect_order_fraud_score`. Checkout only does one insert.
- Record failed order submits in `mconnect_order_fraud_attempt`.
- Cron job every minute scores up to 200 waiting orders with six local rules, each with its own switch and points: IP velocity, email velocity, failed attempts before the order, billing vs shipping country, high value from a new customer, disposable email domain.
- Flag: private order comment with score and reasons at score 50 (configurable).
- Hold: optional, off by default. Puts `new` and `processing` orders on hold at score 80 (configurable).
- Admin email for held orders, optional email for flagged orders.
- Fraud Score column in the Sales > Orders grid.
- Sales > Operations > Fraud Hold Review page.
- CLI `bin/magento mconnect:fraud-hold:score` with a read-only `--order` preview.
- Daily cleanup cron, batched. Errors logged to `var/log/order_fraud_hold.log`. The whole module is off by default.
