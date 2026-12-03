<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model;

use Magento\Sales\Api\Data\OrderInterface;
use Mconnect\OrderFraudHold\Model\ResourceModel\Attempt as AttemptResource;
use Mconnect\OrderFraudHold\Model\ResourceModel\Score as ScoreResource;

/**
 * Adds up the points of every enabled rule. Uses only data in the Magento database.
 */
class Scorer
{
    /** @var Config */
    private $config;

    /** @var ScoreResource */
    private $scoreResource;

    /** @var AttemptResource */
    private $attemptResource;

    public function __construct(Config $config, ScoreResource $scoreResource, AttemptResource $attemptResource)
    {
        $this->config = $config;
        $this->scoreResource = $scoreResource;
        $this->attemptResource = $attemptResource;
    }

    /**
     * @param OrderInterface $order
     * @param array{order_id:int, quote_id:int, customer_id:int, email:string, ip:string, base_grand_total:float, created_at:string} $context
     *        created_at is the order time in UTC, "Y-m-d H:i:s"
     * @return array{score:int, reasons:string[]}
     */
    public function score(OrderInterface $order, array $context): array
    {
        $score = 0;
        $reasons = [];
        $time = strtotime($context['created_at'] . ' UTC');
        if ($time === false) {
            $time = time();
        }
        $until = gmdate('Y-m-d H:i:s', $time);
        $ip = $context['ip'];
        $ipCounted = $ip !== '' && !$this->config->isIpIgnored($ip);
        $email = $context['email'];
        $orderId = $context['order_id'];

        if ($ipCounted && $this->config->isRuleEnabled('ip')) {
            $limit = $this->config->getRuleInt('ip', 'limit', 3);
            $hours = $this->config->getRuleInt('ip', 'hours', 24);
            $count = $this->scoreResource->countRecentByIp($ip, gmdate('Y-m-d H:i:s', $time - $hours * 3600), $until, $orderId);
            if ($count >= $limit) {
                $points = $this->config->getRulePoints('ip');
                $score += $points;
                $reasons[] = sprintf('IP %s placed %d other orders in the last %d hours (+%d)', $ip, $count, $hours, $points);
            }
        }

        if ($email !== '' && $this->config->isRuleEnabled('email')) {
            $limit = $this->config->getRuleInt('email', 'limit', 3);
            $hours = $this->config->getRuleInt('email', 'hours', 24);
            $count = $this->scoreResource->countRecentByEmail($email, gmdate('Y-m-d H:i:s', $time - $hours * 3600), $until, $orderId);
            if ($count >= $limit) {
                $points = $this->config->getRulePoints('email');
                $score += $points;
                $reasons[] = sprintf('Email %s placed %d other orders in the last %d hours (+%d)', $email, $count, $hours, $points);
            }
        }

        if ($this->config->isRuleEnabled('failed')) {
            $limit = $this->config->getRuleInt('failed', 'limit', 3);
            $minutes = $this->config->getRuleInt('failed', 'minutes', 60);
            $count = $this->attemptResource->countRecent(
                $context['quote_id'] > 0 ? $context['quote_id'] : null,
                $ipCounted ? $ip : '',
                gmdate('Y-m-d H:i:s', $time - $minutes * 60),
                $until
            );
            if ($count >= $limit) {
                $points = $this->config->getRulePoints('failed');
                $score += $points;
                $reasons[] = sprintf('%d failed order attempts in the last %d minutes before this order (+%d)', $count, $minutes, $points);
            }
        }

        if ($this->config->isRuleEnabled('country')) {
            $billing = $order->getBillingAddress();
            $shipping = $this->getShippingAddress($order);
            if ($billing && $shipping) {
                $billingCountry = strtoupper((string)$billing->getCountryId());
                $shippingCountry = strtoupper((string)$shipping->getCountryId());
                if ($billingCountry !== '' && $shippingCountry !== '' && $billingCountry !== $shippingCountry) {
                    $points = $this->config->getRulePoints('country');
                    $score += $points;
                    $reasons[] = sprintf('Billing country %s, shipping country %s (+%d)', $billingCountry, $shippingCountry, $points);
                }
            }
        }

        if ($this->config->isRuleEnabled('new_value')) {
            $amount = $this->config->getNewCustomerAmount();
            $total = $context['base_grand_total'];
            if ($total >= $amount && $this->isNewCustomer($context, $until)) {
                $points = $this->config->getRulePoints('new_value');
                $score += $points;
                $reasons[] = sprintf(
                    'New customer, order total %s at or above %s (+%d)',
                    number_format($total, 2, '.', ''),
                    number_format($amount, 2, '.', ''),
                    $points
                );
            }
        }

        if ($email !== '' && $this->config->isRuleEnabled('disposable')) {
            $domain = $this->matchDisposable($email);
            if ($domain !== '') {
                $points = $this->config->getRulePoints('disposable');
                $score += $points;
                $reasons[] = sprintf('Disposable email domain %s (+%d)', $domain, $points);
            }
        }

        return ['score' => $score, 'reasons' => $reasons];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function isNewCustomer(array $context, string $untilUtc): bool
    {
        if ($context['customer_id'] > 0) {
            return $this->scoreResource->countEarlierCustomerOrders($context['customer_id'], $context['order_id']) === 0;
        }
        if ($context['email'] === '') {
            return true;
        }
        return !$this->scoreResource->hasEarlierEmailOrder($context['email'], $untilUtc, $context['order_id']);
    }

    /**
     * Returns the listed domain that matches the email domain or one of its parent domains, or ''.
     */
    private function matchDisposable(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '';
        }
        $domain = strtolower(substr($email, $at + 1));
        if ($domain === '') {
            return '';
        }
        $listed = array_flip($this->config->getDisposableDomains());
        $parts = explode('.', $domain);
        while (count($parts) >= 2) {
            $candidate = implode('.', $parts);
            if (isset($listed[$candidate])) {
                return $candidate;
            }
            array_shift($parts);
        }
        return '';
    }

    /**
     * @return \Magento\Sales\Api\Data\OrderAddressInterface|null
     */
    private function getShippingAddress(OrderInterface $order)
    {
        if ($order->getIsVirtual()) {
            return null;
        }
        if (method_exists($order, 'getShippingAddress')) {
            $address = $order->getShippingAddress();
            return $address ?: null;
        }
        return null;
    }
}
