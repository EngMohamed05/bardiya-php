<?php

declare(strict_types=1);

namespace BardiyaMap\Sdk;

use BardiyaMap\Sdk\Api\TrackingApi;
use BardiyaMap\Sdk\Model\TrackingBatchIngestRequest;
use BardiyaMap\Sdk\Model\TrackingBatchIngestResponse;
use BardiyaMap\Sdk\Model\TrackingIngestEventCreate;
use BardiyaMap\Sdk\Model\TrackingIngestResponse;

/**
 * Device-scoped tracking ingest.
 *
 * Built from a short-lived ingest credential issued by a backend, plus the
 * organization the credential belongs to. The credential authorizes ingest into
 * its own session only: it cannot read history, list sessions or change lifecycle
 * state. This is the credential shape a mobile application may hold.
 */
final class IngestClient
{
    public function __construct(
        private readonly TrackingApi $tracking,
        private readonly string $organizationId,
    ) {
    }

    /**
     * Sends one location or heartbeat event. Replays are safe: the platform
     * deduplicates on `client_event_id`.
     */
    public function sendLocation(
        string $sessionId,
        TrackingIngestEventCreate $event
    ): TrackingIngestResponse {
        return $this->tracking->sendLocationWithIngestCredential(
            $sessionId,
            $event,
            $this->organizationId
        );
    }

    /** Sends a batch; every event is charged against the same session quota. */
    public function sendLocationBatch(
        string $sessionId,
        TrackingBatchIngestRequest $batch
    ): TrackingBatchIngestResponse {
        return $this->tracking->sendLocationBatchWithIngestCredential(
            $sessionId,
            $batch,
            $this->organizationId
        );
    }
}
