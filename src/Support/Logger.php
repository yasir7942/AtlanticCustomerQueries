<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Application log in storage/logs (outside public_html).
 * Callers must not pass passwords, keys, push tokens or inquiry/message bodies; context values are truncated.
 */
final class Logger
{
    /** @var list<array{level:string,message:string,context:array}> captured lines when created with memory() */
    public array $records = [];

    private bool $memory = false;

    public function __construct(private string $dir, private bool $infoEnabled = true)
    {
    }

    /** A logger that keeps lines in $records instead of writing files (tests). */
    public static function memory(): self
    {
        $logger = new self('');
        $logger->memory = true;
        return $logger;
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    /** Routine events (notification webhooks, registrations). Disable with NOTIFY_LOG_INFO=false. */
    public function info(string $message, array $context = []): void
    {
        if ($this->infoEnabled) {
            $this->write('INFO', $message, $context);
        }
    }

    public function withInfo(bool $enabled): self
    {
        $copy = clone $this;
        $copy->infoEnabled = $enabled;
        return $copy;
    }

    /** Short, non-reversible fingerprint for correlating a secret value (e.g. a push token) across log lines. */
    public static function fingerprint(string $value): string
    {
        return substr(hash('sha256', $value), 0, 10);
    }

    private function write(string $level, string $message, array $context): void
    {
        $clean = [];
        foreach ($context as $k => $v) {
            $clean[$k] = is_scalar($v) || $v === null ? ($v === null ? null : mb_substr((string) $v, 0, 500)) : gettype($v);
        }
        if ($this->memory) {
            $this->records[] = ['level' => $level, 'message' => $message, 'context' => $clean];
            return;
        }
        if (!is_dir($this->dir) || !is_writable($this->dir)) {
            error_log('[inquiry-manager] ' . $level . ' ' . $message);
            return;
        }
        $line = sprintf(
            "[%s] %s %s %s\n",
            gmdate('Y-m-d\TH:i:s\Z'),
            $level,
            str_replace(["\r", "\n"], ' ', $message),
            $clean ? json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ''
        );
        @file_put_contents($this->dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}
