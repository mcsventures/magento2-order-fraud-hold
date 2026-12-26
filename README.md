# Magento 2 Order Fraud Hold

Free Magento 2 module from M-Connect Media. It gives every new order a fraud score from simple local rules, adds a private comment to risky orders, shows the score in the orders grid, and can put high scoring orders on hold before anyone ships them.

- Product page: [mconnectmedia.com/magento-2-order-fraud-hold.html](https://www.mconnectmedia.com/magento-2-order-fraud-hold.html)
- Background and manual checks: [Magento fraud prevention rules you can run without a paid service](https://www.mconnectmedia.com/blog/magento-fraud-prevention-rules/)

## The problem

Magento places every order that passes payment. It has no risk score of its own. The `fraud` order status only appears when a payment gateway tells Magento the authorized amount looks wrong. So when one IP address places six orders in an hour with six different cards, or a first-time customer orders $2,000 of stock to a different country from a throwaway email address, the order looks the same as any other in Sales > Orders. Most stores find out when the chargebacks arrive.

Paid fraud services catch this, but they cost a yearly or monthly fee and send your customer data to a third party. Many of the warning signs they look for are already in your own database.

## What this module does

- Queues each new order in the table `mconnect_order_fraud_score` the moment it is placed. That is the only work done during checkout: one small insert.
- A cron job runs every minute and scores up to 200 waiting orders. Each rule has its own Enabled switch and points:

| Rule | Default | Adds points when |
|---|---|---|
| Many orders from one IP | 30 points | the IP address already placed 3 orders in the last 24 hours |
| Many orders from one email | 30 points | the email address already placed 3 orders in the last 24 hours |
| Failed attempts before the order | 30 points | order placement failed 3 times for the same cart or IP in the 60 minutes before (for example declined cards) |
| Billing and shipping country differ | 20 points | the billing country is not the shipping country |
| High value from a new customer | 25 points | the order total is 500 or more in base currency and the customer has no earlier order |
| Disposable email domain | 40 points | the email domain is on the list (30 common throwaway domains, editable) |

- **Flag** (score 50 or more): adds an order comment such as `Fraud Hold score 60 (flag at 50). Order flagged for review. Reasons: Disposable email domain mailinator.com (+40); Billing country US, shipping country CA (+20).` The comment is not visible to the customer and no customer email is sent.
- **Hold** (score 80 or more, off by default): puts the order on hold with Magento's own hold action, so it cannot be invoiced or shipped until someone presses Unhold. Only orders in state `new` or `processing` are held.
- **Admin email** when an order is held, with the order number, score, reasons, customer email and IP address. Optional email for flagged orders too.
- **Fraud Score column** in Sales > Orders, with a number range filter.
- **Sales > Operations > Fraud Hold Review**: flagged, held, all scored, waiting and error lists, 50 rows per page, each with a link to the order.
- **CLI**: `bin/magento mconnect:fraud-hold:score` scores waiting orders now; `bin/magento mconnect:fraud-hold:score --order=000000123` shows the score of one order and changes nothing.
- A daily cron job deletes scores older than 180 days and failed attempts older than 30 days.

<!-- mcm-screenshots:start -->
## Video guide

[![Order Fraud Hold for Magento 2 video guide](docs/guide-poster.jpg)](docs/guide.mp4)

Click the image to watch the video guide (MP4).

## Screenshots

![Order Fraud Hold for Magento 2: Master switch, flag and hold settings](docs/settings.png)
*Master switch, flag and hold settings* After install the module is off. Once on, it flags orders at score 50 with a private comment, holding stays off until you switch it on, and each rule adds its own points.

![Order Fraud Hold for Magento 2: Flagged orders with their reasons](docs/review-flagged.png)
*Flagged orders with their reasons* Fraud Hold Review lists every order at or above the flag score, with the email, IP, total, score, what the module did and each rule that added points.

![Order Fraud Hold for Magento 2: Fraud Score in the orders grid](docs/orders-grid-fraud-score.png)
*Fraud Score in the orders grid* A Fraud Score column is added to Sales, Orders. Sort by it to see the riskiest orders first, next to their status.

![Order Fraud Hold for Magento 2: A held order explains itself](docs/held-order-comment.png)
*A held order explains itself* The module puts the order on hold and leaves a private comment with the score, both thresholds and the reasons, so whoever opens it knows what to check before clicking Unhold.

![Order Fraud Hold for Magento 2, step by step](docs/flow.gif)

<!-- mcm-screenshots:end -->

Orders from the storefront, REST, GraphQL, PayPal Express and multishipping checkout are all queued. Orders created in the admin are skipped unless you switch that on.

Every observer catches its own errors and writes them to `var/log/order_fraud_hold.log`. A problem in this module never stops an order from being placed.

## What it does not do

- It does not block or cancel orders and never touches payment. A held order still has its payment authorized or captured as before.
- It does not look anything up outside your server. There is no geo-IP check, no MaxMind and no shared blacklist. All rules use data already in Magento.
- It does not hold orders in `pending_payment` or `payment_review`. Those get the comment and an action of "hold not possible".
- If the cron job was down and an order waited more than 24 hours, it is scored but not flagged or held.
- Velocity counts and the "new guest" check only know about orders placed after you enabled the module, and only as far back as "Keep Scores For" (180 days by default). A guest whose last order is older counts as new. Registered customers are checked against all their orders in `sales_order`.
- Failed attempts are counted from Magento's `sales_model_service_quote_submit_failure` event. Cards declined inside a hosted payment form that never reaches Magento are not counted.
- If your store sits behind a proxy or CDN that Magento does not trust, every order shows the proxy IP. Fix the client IP setup first, or switch the IP rule off. When you set the client IP header, also pass the exact IP addresses of your proxies as `trustedProxies` to `Magento\Framework\HTTP\PhpEnvironment\RemoteAddress` (ranges are not supported). With only `alternativeHeaders` set, Magento uses the first address in `X-Forwarded-For`, which any visitor can fake, so the IP rule can be bypassed. Block direct access to the web server too, or a visitor can skip the proxy and send the header themselves. A headless storefront that places every order from one server IP should add that IP to Ignore IP Addresses.
- Scores are a guide. Look at the order before you cancel or refund it.

## Settings

Stores > Configuration > M-Connect Media > Order Fraud Hold. All settings are global (default scope). The module is off after install.

| Setting | Config path | Default |
|---|---|---|
| Enabled | `mconnect_order_fraud_hold/general/enabled` | `0` |
| Score Admin-Created Orders | `mconnect_order_fraud_hold/general/score_admin_orders` | `0` |
| Ignore IP Addresses (one per line) | `mconnect_order_fraud_hold/general/ignore_ips` | empty |
| Flag Orders: Enabled | `mconnect_order_fraud_hold/flag/enabled` | `1` |
| Flag at Score | `mconnect_order_fraud_hold/flag/threshold` | `50` |
| Hold Orders: Enabled | `mconnect_order_fraud_hold/hold/enabled` | `0` |
| Hold at Score | `mconnect_order_fraud_hold/hold/threshold` | `80` |
| Email When an Order Is Held | `mconnect_order_fraud_hold/email/enabled` | `1` |
| Also Email Flagged Orders | `mconnect_order_fraud_hold/email/notify_flagged` | `0` |
| Send To (comma separated) | `mconnect_order_fraud_hold/email/recipients` | empty, uses `trans_email/ident_general/email` |
| Email Sender | `mconnect_order_fraud_hold/email/sender` | `general` |
| IP rule: enabled, points, earlier orders, hours | `mconnect_order_fraud_hold/rule_ip/{enabled,points,limit,hours}` | `1`, `30`, `3`, `24` |
| Email rule: enabled, points, earlier orders, hours | `mconnect_order_fraud_hold/rule_email/{enabled,points,limit,hours}` | `1`, `30`, `3`, `24` |
| Failed attempts rule: enabled, points, attempts, minutes | `mconnect_order_fraud_hold/rule_failed/{enabled,points,limit,minutes}` | `1`, `30`, `3`, `60` |
| Country rule: enabled, points | `mconnect_order_fraud_hold/rule_country/{enabled,points}` | `1`, `20` |
| New customer value rule: enabled, points, amount | `mconnect_order_fraud_hold/rule_new_value/{enabled,points,amount}` | `1`, `25`, `500` |
| Disposable email rule: enabled, points, domains | `mconnect_order_fraud_hold/rule_disposable/{enabled,points,domains}` | `1`, `40`, 30 domains |
| Keep Scores For (Days) | `mconnect_order_fraud_hold/log/retention_days` | `180` |
| Keep Failed Attempts For (Days) | `mconnect_order_fraud_hold/log/attempt_retention_days` | `30` |

A good way to start: enable the module with hold off for two weeks, read the Fraud Hold Review page, adjust points and thresholds, then turn hold on.

The email template is "Order Fraud Hold: Order Alert" (Marketing > Email Templates > Add New Template > Load Template).

## Requirements

| | |
|---|---|
| Magento | Open Source or Adobe Commerce 2.4.4 or later |
| Tested on | 2.4.8 and 2.4.9 |
| PHP | 7.4 or later (any version your Magento release supports) |
| Modules | `Magento_Sales`, `Magento_Quote`, `Magento_Backend`, `Magento_Ui`, `Magento_Email`, `Magento_Config`, `Magento_Store` |

Magento cron must run. Orders are scored by cron, usually within a minute or two of being placed.

## Install with Composer

```bash
composer config repositories.magento2-order-fraud-hold vcs https://github.com/mcsventures/magento2-order-fraud-hold
composer require mconnect/module-order-fraud-hold:^1.0
bin/magento module:enable Mconnect_OrderFraudHold
bin/magento setup:upgrade
bin/magento setup:di:compile        # production mode only
bin/magento cache:flush
```

## Install manually

Copy the repository contents to `app/code/Mconnect/OrderFraudHold`, then run the same `bin/magento` commands as above.

## Check that it works

1. Confirm the module, its tables and the grid column:

```bash
bin/magento module:status Mconnect_OrderFraudHold
mysql -e "SHOW TABLES LIKE 'mconnect_order_fraud%'; SHOW COLUMNS FROM sales_order_grid LIKE 'mconnect_fraud_score';" your_database
```

2. Enable it:

```bash
bin/magento config:set mconnect_order_fraud_hold/general/enabled 1
bin/magento cache:flush config
```

3. Place a guest order with the email `test@mailinator.com`, a billing address in one country and a shipping address in another. Then score it straight away instead of waiting for cron:

```bash
bin/magento mconnect:fraud-hold:score
bin/magento mconnect:fraud-hold:score --order=<the order number>
```

The order scores 60 and gets a Fraud Hold comment. Turn on the Fraud Score column in Sales > Orders to see it in the grid, or open Sales > Operations > Fraud Hold Review.

4. Read the stored scores:

```bash
mysql -e "SELECT increment_id, score, action, reasons FROM mconnect_order_fraud_score ORDER BY entity_id DESC LIMIT 10" your_database
```

Times in the tables are UTC. Held orders, sent emails and errors are logged in `var/log/order_fraud_hold.log`.

## Uninstall

```bash
bin/magento module:disable Mconnect_OrderFraudHold
composer remove mconnect/module-order-fraud-hold
bin/magento setup:upgrade
bin/magento cache:flush
```

Held orders stay on hold; release them with Unhold. If the tables or the grid column are still there afterwards and you do not need the data:

```sql
DROP TABLE mconnect_order_fraud_score;
DROP TABLE mconnect_order_fraud_attempt;
ALTER TABLE sales_order_grid DROP COLUMN mconnect_fraud_score;
```

## Need help with your store?

This module is free under the MIT license and comes without warranty. Report problems in [GitHub issues](https://github.com/mcsventures/magento2-order-fraud-hold/issues).

M-Connect Media builds and maintains Magento 2 stores and extensions. If chargebacks keep coming, or you want someone to review checkout and payment security, see our [Magento security audit](https://www.mconnectmedia.com/magento-security-audit) and [Magento support services](https://www.mconnectmedia.com/magento-support-services), or [contact us](https://www.mconnectmedia.com/contact).

Need a rule that fits your store, for example a score for certain products or shipping methods? Our [Magento module development](https://www.mconnectmedia.com/magento-module-development) team can add it.

## More free extensions from M-Connect Media

- Payflow Guard: [GitHub](https://github.com/mcsventures/magento2-payflow-guard), [product page](https://www.mconnectmedia.com/magento-2-payflow-guard.html)
- Failed Payment Log: [GitHub](https://github.com/mcsventures/magento2-failed-payment-log), [product page](https://www.mconnectmedia.com/magento-2-failed-payment-log.html)
- Guest Cart Guard: [GitHub](https://github.com/mcsventures/magento2-guest-cart-guard), [product page](https://www.mconnectmedia.com/magento-2-guest-cart-guard.html)
- Pending Order Cancel: [GitHub](https://github.com/mcsventures/magento2-pending-order-cancel), [product page](https://www.mconnectmedia.com/magento-2-pending-order-cancel.html)
- Spam Registration Blocker: [GitHub](https://github.com/mcsventures/magento2-spam-registration-blocker), [product page](https://www.mconnectmedia.com/magento-2-spam-registration-blocker.html)
- Admin Login Alert: [GitHub](https://github.com/mcsventures/magento2-admin-login-alert), [product page](https://www.mconnectmedia.com/magento-2-admin-login-alert.html)

- Guest Coupon Limit: [GitHub](https://github.com/mcsventures/magento2-guest-coupon-limit) | [Product page](https://www.mconnectmedia.com/magento-2-guest-coupon-limit.html)

- Order Comment Author: [GitHub](https://github.com/mcsventures/magento2-order-comment-author) | [Product page](https://www.mconnectmedia.com/magento-2-order-comment-author.html)

All our Magento 2 extensions: [https://www.mconnectmedia.com/magento-2-extensions.html](https://www.mconnectmedia.com/magento-2-extensions.html)

## License

MIT. See [LICENSE](LICENSE).
