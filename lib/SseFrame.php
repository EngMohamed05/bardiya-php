<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk;

/** One server-sent event from a tracking session stream. */
final class SseFrame
{
    public function __construct(
        /** `snapshot`, `location`, `heartbeat`, `limit` or `closed`. */
        public readonly ?string $type,
        /** Event id; a `location` frame carries `<session_id>:<state_version>`. */
        public readonly ?string $id,
        /** Raw `data:` payload. */
        public readonly string $data,
    ) {
    }

    public function json(): array
    {
        $decoded = json_decode($this->data, true);
        return is_array($decoded) ? $decoded : [];
    }
}
