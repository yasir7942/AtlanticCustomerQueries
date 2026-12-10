<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Auth\SessionVerifier;
use App\Notifications\Auth\WhatomateSessionVerifier;
use App\Notifications\Devices\DeviceRepository;
use App\Notifications\Devices\DeviceService;
use App\Notifications\Directory\CachingDirectory;
use App\Notifications\Directory\RecipientDirectory;
use App\Notifications\Directory\WhatomateApiDirectory;
use App\Notifications\Net\CurlHttpClient;
use App\Notifications\Net\HttpClient;
use App\Notifications\Organizations\OrganizationRepository;
use App\Notifications\Push\ExpoPushClient;
use App\Notifications\Push\PushMessageBuilder;
use App\Notifications\Queue\DeliveryRepository;
use App\Notifications\Queue\EventRepository;
use App\Notifications\Queue\ProviderIssueRepository;
use App\Notifications\Queue\RuntimeState;
use App\Notifications\Support\Clock;
use App\Notifications\Support\SecretBox;
use App\Notifications\Support\SystemClock;
use App\Notifications\Worker\Backoff;
use App\Notifications\Worker\DeliverySender;
use App\Notifications\Worker\FanOutProcessor;
use App\Notifications\Worker\Pruner;
use App\Notifications\Worker\ReceiptProcessor;
use App\Notifications\Worker\Runner;
use App\Support\Config;
use App\Support\Database;
use App\Support\Logger;
use App\Support\RateLimiter;

/**
 * Wiring for the notification feature. Uses the application's own MySQL connection, .env
 * configuration and log. Tests replace the HTTP client, clock, session verifier and directory.
 */
final class NotificationServices
{
    public readonly NotifySettings $settings;
    public readonly Logger $logger;

    private ?OrganizationRepository $organizations = null;
    private ?CachingDirectory $cachingDirectory = null;
    private ?Runner $runner = null;

    public function __construct(
        public readonly Config $config,
        public readonly Database $db,
        Logger $logger,
        private ?HttpClient $http = null,
        private ?Clock $clock = null,
        private ?SessionVerifier $sessionVerifier = null,
        private ?RecipientDirectory $directory = null,
        ?NotifySettings $settings = null,
        /** @var (callable(int):void)|null */
        private $sleep = null,
    ) {
        $this->settings = $settings ?? NotifySettings::fromConfig($config);
        $this->logger = $logger->withInfo($this->settings->logInfo);
    }

    public function http(): HttpClient
    {
        return $this->http ??= new CurlHttpClient();
    }

    public function clock(): Clock
    {
        return $this->clock ??= new SystemClock();
    }

    public function secretBox(): ?SecretBox
    {
        return $this->settings->encryptionKey === null ? null : new SecretBox($this->settings->encryptionKey);
    }

    public function organizations(): OrganizationRepository
    {
        return $this->organizations ??= new OrganizationRepository($this->db, $this->secretBox(), $this->clock(), $this->logger);
    }

    public function events(): EventRepository
    {
        return new EventRepository($this->db);
    }

    public function deliveries(): DeliveryRepository
    {
        return new DeliveryRepository($this->db);
    }

    public function devices(): DeviceRepository
    {
        return new DeviceRepository($this->db);
    }

    public function mobileReads(): \App\Notifications\Devices\MobileReadRepository
    {
        return new \App\Notifications\Devices\MobileReadRepository($this->db);
    }

    public function providerIssues(): ProviderIssueRepository
    {
        return new ProviderIssueRepository($this->db);
    }

    public function runtime(): RuntimeState
    {
        return new RuntimeState($this->db);
    }

    public function rateLimiter(): RateLimiter
    {
        return new RateLimiter($this->db);
    }

    public function sessionVerifier(): SessionVerifier
    {
        return $this->sessionVerifier ??= new WhatomateSessionVerifier(
            $this->http(),
            $this->settings->whatomateUrl,
            $this->settings->whatomateTlsVerify,
            $this->settings->whatomateTimeoutSeconds,
            $this->logger,
        );
    }

    public function apiDirectory(): WhatomateApiDirectory
    {
        return new WhatomateApiDirectory($this->http(), $this->settings->whatomateUrl, $this->settings->whatomateTlsVerify, $this->settings->whatomateTimeoutSeconds, $this->clock());
    }

    /** The cached directory used for fan-out and dispatch. */
    public function directory(): CachingDirectory
    {
        return $this->cachingDirectory ??= new CachingDirectory($this->directory ?? $this->apiDirectory(), $this->clock(), $this->settings->directoryCacheTtlSeconds, $this->db);
    }

    public function deviceService(): DeviceService
    {
        return new DeviceService($this->devices(), $this->deliveries(), $this->settings, $this->clock(), $this->logger);
    }

    public function expo(): ExpoPushClient
    {
        return new ExpoPushClient($this->http(), $this->settings->expoPushUrl, $this->settings->expoReceiptsUrl, $this->settings->expoAccessToken, $this->settings->expoTimeoutSeconds);
    }

    public function messageBuilder(): PushMessageBuilder
    {
        return new PushMessageBuilder($this->settings);
    }

    public function backoff(): Backoff
    {
        return new Backoff($this->settings->backoffBaseSeconds, $this->settings->backoffMaxSeconds);
    }

    public function fanOut(): FanOutProcessor
    {
        return new FanOutProcessor(
            $this->events(), $this->deliveries(), $this->devices(), $this->directory(), $this->organizations(),
            $this->settings, $this->backoff(), $this->clock(), $this->logger,
        );
    }

    public function sender(): DeliverySender
    {
        return new DeliverySender(
            $this->deliveries(), $this->devices(), $this->providerIssues(), $this->directory(), $this->organizations(),
            $this->expo(), $this->messageBuilder(), $this->settings, $this->backoff(), $this->clock(), $this->logger,
        );
    }

    public function receipts(): ReceiptProcessor
    {
        return new ReceiptProcessor($this->deliveries(), $this->devices(), $this->providerIssues(), $this->expo(), $this->settings, $this->clock(), $this->logger);
    }

    public function runner(): Runner
    {
        return $this->runner ??= new Runner(
            $this->fanOut(), $this->sender(), $this->receipts(), new Pruner($this->db, $this->settings, $this->clock()),
            $this->runtime(), $this->db, $this->settings, $this->clock(), $this->logger, $this->sleep,
        );
    }

    /** Webhook URL to paste into Whatomate for one organization. */
    public function webhookUrl(string $webhookId): string
    {
        return rtrim((string) $this->config->get('url'), '/') . Api\NotificationApi::PREFIX . '/v1/webhooks/whatomate/' . $webhookId;
    }
}
