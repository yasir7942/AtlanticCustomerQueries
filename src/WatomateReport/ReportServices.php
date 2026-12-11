<?php

declare(strict_types=1);

namespace App\WatomateReport;

use App\Notifications\NotificationServices;

/**
 * Wiring for the Watomate Report. Reuses the notification feature's Whatomate connection: the
 * organizations (encrypted API keys, webhook ids/secrets), NOTIFY_WHATOMATE_URL, TLS and timeout
 * settings, HTTP client, clock and log. No second connection system.
 */
final class ReportServices
{
    private ?WhatomateReportClient $client = null;

    public function __construct(public readonly NotificationServices $n)
    {
    }

    public function client(): WhatomateReportClient
    {
        $s = $this->n->settings;
        return $this->client ??= new WhatomateReportClient($this->n->http(), $s->whatomateUrl, $s->whatomateTlsVerify, max(10, $s->whatomateTimeoutSeconds));
    }

    public function store(): ReportStore
    {
        return new ReportStore($this->n->db);
    }

    public function state(): OrgState
    {
        return new OrgState($this->n->db);
    }

    public function attribution(): Attribution
    {
        return new Attribution($this->n->db);
    }

    public function syncer(): Syncer
    {
        return new Syncer($this->n->db, $this->n->organizations(), $this->client(), $this->store(), $this->attribution(), $this->state(), $this->n->clock(), $this->n->logger);
    }

    public function recorder(): WebhookRecorder
    {
        return new WebhookRecorder($this->store(), $this->state(), $this->attribution(), $this->n->logger);
    }

    /** Whether migration 005 has been applied (the pages show setup instructions otherwise). */
    public function installed(): bool
    {
        try {
            $this->n->db->value('SELECT 1 FROM wr_org_state LIMIT 1');
            return true;
        } catch (\PDOException) {
            return false;
        }
    }
}
