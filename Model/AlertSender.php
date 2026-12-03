<?php
declare(strict_types=1);

namespace Mconnect\OrderFraudHold\Model;

use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Store\Model\Store;
use Psr\Log\LoggerInterface;

class AlertSender
{
    public const TEMPLATE = 'mconnect_order_fraud_hold_alert';

    /** @var TransportBuilder */
    private $transportBuilder;

    /** @var Config */
    private $config;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(TransportBuilder $transportBuilder, Config $config, LoggerInterface $logger)
    {
        $this->transportBuilder = $transportBuilder;
        $this->config = $config;
        $this->logger = $logger;
    }

    /**
     * @param string[] $reasons
     */
    public function send(string $incrementId, int $score, array $reasons, string $actionText, string $email, string $ip): bool
    {
        $recipients = $this->config->getRecipients();
        if (!$recipients) {
            $this->logger->warning('No alert recipient configured and no General Contact email set');
            return false;
        }
        try {
            $this->transportBuilder
                ->setTemplateIdentifier(self::TEMPLATE)
                ->setTemplateOptions([
                    'area' => FrontNameResolver::AREA_CODE,
                    'store' => Store::DEFAULT_STORE_ID,
                ])
                ->setTemplateVars([
                    'increment_id' => $incrementId,
                    'score' => (string)$score,
                    'action' => $actionText,
                    'reasons' => $reasons ? implode('; ', $reasons) : '-',
                    'email' => $email !== '' ? $email : '-',
                    'ip' => $ip !== '' ? $ip : '-',
                ])
                ->setFromByScope($this->config->getSenderIdentity(), Store::DEFAULT_STORE_ID);
            foreach ($recipients as $to) {
                $this->transportBuilder->addTo($to);
            }
            $this->transportBuilder->getTransport()->sendMessage();
            $this->logger->info('Alert email sent', ['order' => $incrementId, 'to' => implode(',', $recipients)]);
            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Alert email failed: ' . $e->getMessage(), ['order' => $incrementId]);
            return false;
        }
    }
}
