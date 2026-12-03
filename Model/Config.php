<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Orders are scored in cron, outside any store view, so every value is read at default scope.
 */
class Config
{
    private const PREFIX = 'mconnect_order_fraud_hold/';
    private const XML_PATH_GENERAL_EMAIL = 'trans_email/ident_general/email';

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    public function isEnabled(): bool
    {
        return $this->flag('general/enabled');
    }

    public function scoreAdminOrders(): bool
    {
        return $this->flag('general/score_admin_orders');
    }

    /**
     * @return string[]
     */
    public function getIgnoredIps(): array
    {
        return $this->lines('general/ignore_ips');
    }

    public function isIpIgnored(string $ip): bool
    {
        return $ip !== '' && in_array($ip, $this->getIgnoredIps(), true);
    }

    public function isFlagEnabled(): bool
    {
        return $this->flag('flag/enabled');
    }

    public function getFlagThreshold(): int
    {
        return $this->positiveInt('flag/threshold', 50);
    }

    public function isHoldEnabled(): bool
    {
        return $this->flag('hold/enabled');
    }

    public function getHoldThreshold(): int
    {
        return $this->positiveInt('hold/threshold', 80);
    }

    public function isEmailEnabled(): bool
    {
        return $this->flag('email/enabled');
    }

    public function isEmailFlaggedEnabled(): bool
    {
        return $this->flag('email/notify_flagged');
    }

    public function getSenderIdentity(): string
    {
        $value = trim((string)$this->value('email/sender'));
        return $value !== '' ? $value : 'general';
    }

    /**
     * @return string[]
     */
    public function getRecipients(): array
    {
        $result = [];
        foreach (explode(',', (string)$this->value('email/recipients')) as $email) {
            $email = trim($email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $result[] = $email;
            }
        }
        if (!$result) {
            $fallback = trim((string)$this->scopeConfig->getValue(self::XML_PATH_GENERAL_EMAIL));
            if ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_EMAIL)) {
                $result[] = $fallback;
            }
        }
        return array_values(array_unique($result));
    }

    public function isRuleEnabled(string $rule): bool
    {
        return $this->flag('rule_' . $rule . '/enabled');
    }

    public function getRulePoints(string $rule): int
    {
        $value = (int)$this->value('rule_' . $rule . '/points');
        return $value > 0 ? $value : 0;
    }

    public function getRuleInt(string $rule, string $field, int $default): int
    {
        return $this->positiveInt('rule_' . $rule . '/' . $field, $default);
    }

    public function getNewCustomerAmount(): float
    {
        $value = (float)$this->value('rule_new_value/amount');
        return $value > 0 ? $value : 500.0;
    }

    /**
     * @return string[] lower case domains
     */
    public function getDisposableDomains(): array
    {
        $result = [];
        foreach ($this->lines('rule_disposable/domains') as $domain) {
            $domain = strtolower(ltrim($domain, '@.'));
            if ($domain !== '') {
                $result[] = $domain;
            }
        }
        return array_values(array_unique($result));
    }

    public function getRetentionDays(): int
    {
        return $this->positiveInt('log/retention_days', 180);
    }

    public function getAttemptRetentionDays(): int
    {
        return $this->positiveInt('log/attempt_retention_days', 30);
    }

    /**
     * @return string[]
     */
    private function lines(string $path): array
    {
        $parts = preg_split('/[\s,]+/', (string)$this->value($path));
        $result = [];
        foreach ($parts ?: [] as $part) {
            $part = trim($part);
            if ($part !== '') {
                $result[] = $part;
            }
        }
        return $result;
    }

    /**
     * @return mixed
     */
    private function value(string $path)
    {
        return $this->scopeConfig->getValue(self::PREFIX . $path);
    }

    private function flag(string $path): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . $path);
    }

    private function positiveInt(string $path, int $default): int
    {
        $value = (int)$this->value($path);
        return $value > 0 ? $value : $default;
    }
}
