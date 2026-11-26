<?php

namespace App\Application;

use Illuminate\Support\Facades\Gate;
use RuntimeException;

class DevelopmentUpdatePreferences
{
    public function available(): bool
    {
        return config('development.appliance_mode') && is_writable(config('appliance.update_preferences'));
    }

    public function automatic(): bool
    {
        return ($this->preferences()['automatic'] ?? false) === true;
    }

    public function setAutomatic(bool $enabled): void
    {
        $this->preferences(['automatic' => $enabled]);
    }

    public function postUpdateRevision(): ?string
    {
        if (! $this->available()) {
            return null;
        }
        $revision = $this->status()['post_update_pending'] ?? null;

        return is_string($revision) && $revision !== ($this->preferences()['acknowledged_revision'] ?? null) ? $revision : null;
    }

    public function acknowledge(string $revision): void
    {
        if ($revision === $this->postUpdateRevision()) {
            $this->preferences(['acknowledged_revision' => $revision]);
        }
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $path = config('appliance.update_status');
        $state = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($state) ? $state : [];
    }

    /** @param array<string, bool|string> $changes
     * @return array<string, mixed>
     */
    private function preferences(array $changes = []): array
    {
        if ($changes !== []) {
            Gate::authorize('administrative-configuration');
            abort_unless($this->available(), 404);
        }
        if (! $this->available()) {
            return [];
        }

        $stream = @fopen(config('appliance.update_preferences'), $changes === [] ? 'r' : 'r+');
        if ($stream === false) {
            throw new RuntimeException('Could not open update preferences.');
        }
        try {
            if (! flock($stream, $changes === [] ? LOCK_SH : LOCK_EX)) {
                throw new RuntimeException('Could not lock update preferences.');
            }
            $saved = json_decode((string) stream_get_contents($stream, 4097), true);
            $saved = is_array($saved) ? $saved : [];
            if ($changes !== []) {
                if (isset($changes['acknowledged_revision'])
                    && $changes['acknowledged_revision'] !== ($this->status()['post_update_pending'] ?? null)) {
                    return $saved;
                }
                $saved = array_replace($saved, $changes);
                $raw = json_encode($saved, JSON_THROW_ON_ERROR);
                if (! rewind($stream) || ! ftruncate($stream, 0) || fwrite($stream, $raw) !== strlen($raw)
                    || ! fflush($stream) || ! fsync($stream)) {
                    throw new RuntimeException('Could not save update preferences.');
                }
            }

            return $saved;
        } finally {
            fclose($stream);
        }
    }
}
